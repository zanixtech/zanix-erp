<?php

namespace App\Selling\Controllers;

use App\Accounting\ExchangeRates;
use App\Accounting\Taxes\TaxAccounts;
use App\Accounting\Taxes\TaxCalculator;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Permissions\SecurityLog;
use App\Printing\Money;
use App\Selling\Approvals;
use App\Selling\MissingPrice;
use App\Selling\PartyAccounts;
use App\Selling\PriceLookup;
use App\Selling\PricingRules;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What every selling and buying document shares (spec §6.3): the party's
 * defaults, lines priced from the price list in the document's currency,
 * discounts, units, taxes and totals. Quotations, orders, deliveries,
 * receipts and invoices build on it.
 */
abstract class TransactionController extends DocumentController
{
    /** sales or purchase */
    abstract protected function kind(): string;

    abstract protected function partyField(): string;

    abstract protected function partyType(): string;

    /** The line's account field, if the document posts lines to accounts. */
    protected function accountField(): ?string
    {
        return null;
    }

    /** Why this document can't be for the party chosen (or for none), or null. */
    protected function partyError(?object $party, array $data): ?string
    {
        return $party && $party->is_enabled ? null : __('Choose an enabled :party.', ['party' => __($this->partyType())]);
    }

    /** Checks across the whole document that only this kind needs. */
    protected function documentErrors(array $data, ?Document $existing): array
    {
        return [];
    }

    /** Checks of one line that only this kind of document needs. */
    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        return [];
    }

    public function prepare(array $data): array
    {
        return $this->prepareLines($data);
    }

    /** Every line has a price before the document counts. */
    public function beforeSubmit(Document $document): void
    {
        foreach (app(DocumentService::class)->rows($document, 'items')->values() as $i => $row) {
            if ($row->rate === null) {
                throw ValidationException::withMessages(["items.{$i}.rate" => __('Row :n', ['n' => $i + 1]).': '.($this->missingPrice($row->attributesToArray(), $document->attributesToArray()) ?? __('Enter the rate.'))]);
            }
        }
        $this->checkApproval($document);
    }

    /** A manager's PIN typed on the document: who approves (the PIN itself is never kept). */
    protected function readApprovalPin(array $data): array
    {
        if (! array_key_exists('approval_pin', $data)) {
            return $data;
        }
        if (filled($data['approval_pin'])) {
            $approver = app(Approvals::class)->approverFor((string) $data['approval_pin']);
            if ($approver) {
                $data['approved_by_id'] = $approver->id;
                $data['approved_by'] = $approver->name;
            } else {
                throw ValidationException::withMessages(['approval_pin' => __('That approval PIN doesn\'t belong to a manager. Check it and type it again.')]);
            }
        }
        $data['approval_pin'] = null;

        return $data;
    }

    /** Refuses what needs approval without it (spec §6.3), and logs the approval it has. */
    protected function checkApproval(Document $document): void
    {
        $user = auth()->user();
        if (! $document->docType()->field('approval_pin') || ! $user instanceof User) {
            return;
        }
        $reasons = app(Approvals::class)->needed($document, $user);
        if (! $reasons) {
            return;
        }
        $approvedBy = $document->approved_by;
        if (! $document->approved_by_id && app(Approvals::class)->canApprove($user) && ! $this->needsManagerPin($document)) {
            $approvedBy = $user->name; // a manager approves their own
        } elseif (! $document->approved_by_id) {
            throw ValidationException::withMessages(['approval_pin' => implode(' ', $reasons).' '.__('Ask a manager to type their approval PIN in "Manager PIN", save, then submit again.')]);
        }
        app(SecurityLog::class)->record(SecurityLog::OVERRIDE_APPROVED, [
            'document' => $document->docType()->displayLabel().' '.$document->name, 'reasons' => $reasons, 'approved_by' => $approvedBy,
        ]);
    }

    /** When even a manager must type their PIN (e.g. a return without a receipt), rather than approving their own. */
    protected function needsManagerPin(Document $document): bool
    {
        return false;
    }

    /**
     * The discount off the whole document (ERPNext's additional discount): a % of the total, or an amount.
     *
     * @return array{0: array, 1: string} the document and its discount off the whole
     */
    protected function documentDiscount(array $data, string $gross): array
    {
        if (! $this->hasDocumentDiscount()) {
            return [$data, '0'];
        }
        $percent = Decimal::is($data['additional_discount_percentage'] ?? null) && bccomp((string) $data['additional_discount_percentage'], '0', 9) > 0
            ? (string) $data['additional_discount_percentage'] : null;
        if ($percent === null && filled($data['discount_amount'] ?? null) && ! Decimal::is($data['discount_amount'])) {
            return [$data, '0']; // "1,000" or " 500": kept as typed, so the field check says what is wrong rather than it becoming 0
        }
        $amount = $percent !== null
            ? TaxCalculator::round(bcdiv(bcmul($gross, $percent, 12), '100', 12))
            : (Decimal::is($data['discount_amount'] ?? null) ? bcadd((string) $data['discount_amount'], '0', 3) : '0.000');
        $amount = bccomp($amount, '0', 3) > 0 ? (bccomp($amount, $gross, 3) > 0 ? $gross : $amount) : '0.000';
        $data['discount_amount'] = $amount; // kept even when 0, so the territory's usual discount isn't filled in again

        return [$data, $amount];
    }

    /** Quotations, orders, delivery notes and sales invoices take a discount off the whole document. */
    protected function hasDocumentDiscount(): bool
    {
        return $this->kind() === 'sales' && ! $this instanceof ReturnController;
    }

    /** Sales invoices and returns post to the customer's receivable account. */
    protected function postsReceivable(): bool
    {
        return false;
    }

    /** Sales invoice and return lines keep their share of the invoice discount, to book it to a discount account. */
    protected function keepsDiscountShare(): bool
    {
        return $this->postsReceivable();
    }

    /**
     * A line's net amount before its share of the document discount, booked as the full sale with a discount account.
     * With a tax included in the price the share was cut from the price with tax, so only its part without tax is added back.
     */
    protected function beforeDiscount(object $row): string
    {
        $share = (string) ($row->distributed_discount_amount ?? '0') ?: '0';
        if (bccomp($share, '0', 3) === 0) {
            return (string) $row->net_amount;
        }
        $after = $this->afterDiscount($row, $share);
        $withoutTax = bccomp($after, '0', 3) !== 0 ? TaxCalculator::round(bcdiv(bcmul($share, (string) $row->net_amount, 12), $after, 12)) : $share;

        return bcadd((string) $row->net_amount, $withoutTax, 3);
    }

    /** A line's amount after its share of the document discount (an invoice line's amount is before it). */
    protected function afterDiscount(object $row, string $share): string
    {
        return bcsub((string) $row->amount, $share, 3);
    }

    /** Lines that take goods out of stock keep their cost-of-goods account. */
    protected function hasCogsAccount(): bool
    {
        return false;
    }

    /** Takes a whole-document discount off the lines in proportion; the last line takes the rounding. */
    private static function spread(array $lines, string $discount, string $gross): array
    {
        if (bccomp($discount, '0', 3) <= 0 || bccomp($gross, '0', 3) <= 0) {
            return $lines;
        }
        $left = $discount;
        $last = array_key_last($lines);
        foreach ($lines as $i => $line) {
            $share = $i === $last ? $left : TaxCalculator::round(bcdiv(bcmul((string) $line['amount'], $discount, 12), $gross, 12));
            $lines[$i]['amount'] = bcsub((string) $line['amount'], $share, 3);
            $lines[$i]['share'] = $share;
            $left = bcsub($left, $share, 3);
        }

        return $lines;
    }

    /** Returns don't: they take back what the invoice charged. */
    protected function appliesPricingRules(): bool
    {
        return true;
    }

    /** Party defaults, price list, currency, taxes, priced lines and totals (no ledger, no stock). */
    /** A sales return keeps the territory of the sale it returns; other sales documents take the customer's. */
    protected function keepsTerritory(): bool
    {
        return false;
    }

    /**
     * The line's discount as an amount off the row's total: nothing when it is 0, and it takes the place of a
     * percentage a pricing rule gave. A line copied from an earlier document whose price is gone keeps its rate.
     */
    private static function amountOff(array $row): array
    {
        if (! Decimal::is($row['discount_amount'] ?? null)) {
            return $row;
        }
        $copied = array_filter(array_keys(PricingRules::SOURCES), fn (string $link) => filled($row[$link] ?? null)) !== [];
        if (bccomp((string) $row['discount_amount'], '0', 3) === 0 || ($copied && $row['price_list_rate'] === null && filled($row['rate'] ?? null))) {
            return ['discount_amount' => null] + $row;
        }
        $percent = $row['discount_percentage'] ?? null;
        if (Decimal::is($percent) && (bccomp((string) $percent, '0', 9) === 0 || PricingRules::fromRule($row))) {
            $row['discount_percentage'] = null;
        }

        return $row;
    }

    /** To three decimals, halves away from zero; a discount above the row's total gives a negative rate (refused later). */
    private static function roundEitherWay(string $value): string
    {
        return bccomp($value, '0', 9) < 0 ? bcsub($value, '0.0005', 3) : TaxCalculator::round($value);
    }

    /** The unit, the price and a pricing rule's discount show on the line as soon as its item is chosen. */
    public function rowFills(): array
    {
        return ['items' => $this->appliesPricingRules() ? ['uom_id', 'rate', 'discount_percentage'] : ['uom_id', 'rate']];
    }

    /** A line has one discount or a rate of its own; another item or unit has another price. */
    public function rowClears(): array
    {
        if (! $this->appliesPricingRules()) {
            return [];
        }
        // A typed rate is only given up when the price list has one to put in its place.
        $rate = ['rate' => 'price_list_rate'];

        return ['items' => [
            'item_id' => ['uom_id' => null] + $rate,
            'uom_id' => $rate,
            'discount_percentage' => ['discount_amount' => null] + $rate,
            'discount_amount' => ['discount_percentage' => null] + $rate,
            'rate' => ['discount_percentage' => null, 'discount_amount' => null],
        ]];
    }

    /** Under an empty rate: why there is no price. */
    public function rowHints(array $data): array
    {
        $hints = [];
        foreach (array_values($data['items'] ?? []) as $i => $row) {
            if ($reason = $this->missingPrice($row, $data)) {
                $hints['items'][$i]['rate'] = $reason;
            }
        }

        return $hints;
    }

    private function missingPrice(array $row, array $data): ?string
    {
        if (blank($row['item_id'] ?? null) || filled($row['rate'] ?? null) || blank($data['currency_id'] ?? null)) {
            return null;
        }

        return app(MissingPrice::class)->reason((int) $row['item_id'], filled($data['price_list_id'] ?? null) ? (int) $data['price_list_id'] : null,
            filled($row['uom_id'] ?? null) ? (int) $row['uom_id'] : null, Carbon::parse($data['posting_date'] ?? now())->toDateString(), (int) $data['currency_id']);
    }

    /** The lines, with one more for each quantity given free by hand (sales invoices). */
    protected function withGivenFree(array $rows): array
    {
        return $rows;
    }

    /** Whether taxes are worked out on this document: as the company's switch says. */
    protected function isTaxed(Company $company, array $data): bool
    {
        return (bool) $company->taxes_enabled;
    }

    protected function prepareLines(array $data): array
    {
        $data = $this->readApprovalPin($data);
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        $party = filled($data[$this->partyField()] ?? null) ? DB::table($this->partyType().'s')->find($data[$this->partyField()]) : null;
        if (! $company) {
            return $data;
        }
        $date = Carbon::parse($data['posting_date'] ?? now())->toDateString();

        $data['price_list_id'] = ($data['price_list_id'] ?? null) ?: ($party?->default_price_list_id
            ?: PriceLookup::mainList($this->kind() === 'sales'));
        $listCurrency = DB::table('price_lists')->where('id', $data['price_list_id'])->value('currency_id');
        $data['currency_id'] = ($data['currency_id'] ?? null) ?: ($listCurrency ?? $company->default_currency_id);
        if ((int) $data['currency_id'] === (int) $company->default_currency_id) {
            $data['conversion_rate'] = '1';
        } elseif (blank($data['conversion_rate'] ?? null)) {
            $data['conversion_rate'] = $this->rate($company, (int) $data['currency_id'], (int) $company->default_currency_id, $date);
        }
        $data['payment_terms_template_id'] = ($data['payment_terms_template_id'] ?? null) ?: $party?->payment_terms_template_id;
        // The territory's accounts (spec §6.3, NLD's "Territories Account"): its warehouse and usual discount when the document has none.
        $territory = null;
        if ($this->kind() === 'sales') {
            // Always the customer's (a return keeps its invoice's): it isn't chosen per document.
            $data['territory_id'] = $this->keepsTerritory() && filled($data['territory_id'] ?? null) ? $data['territory_id'] : $party?->territory_id;
            $territory = PartyAccounts::territory($company->id, filled($data['territory_id']) ? (int) $data['territory_id'] : null);
            if ($territory?->warehouse_id && blank($data['set_warehouse_id'] ?? null)) {
                $data['set_warehouse_id'] = $territory->warehouse_id;
            }
            if ($territory && $this->hasDocumentDiscount() && ! Decimal::is($data['additional_discount_percentage'] ?? null) && ! Decimal::is($data['discount_amount'] ?? null)) {
                $data['additional_discount_percentage'] = $territory->discount_percentage !== null && bccomp((string) $territory->discount_percentage, '0', 9) > 0 ? $territory->discount_percentage : null;
                // The usual amount is in the company's currency: in the document's own.
                $data['discount_amount'] = $territory->discount_amount !== null && bccomp((string) $territory->discount_amount, '0', 3) > 0 && Decimal::is($data['conversion_rate'] ?? null) && bccomp((string) $data['conversion_rate'], '0', 9) > 0
                    ? TaxCalculator::round(bcdiv((string) $territory->discount_amount, (string) $data['conversion_rate'], 12)) : null;
            }
            // An invoice posts to the customer's receivable account and books its discount to the territory's discount account (a return: its invoice's).
            if ($this->postsReceivable() && ! $this instanceof ReturnController) {
                $data['receivable_account_id'] = PartyAccounts::receivable($company, $party?->id);
                $data['discount_account_id'] = $territory?->discount_account_id;
            }
            // Money taken without saying how goes to the territory's cash payment method (NLD's territory cash account).
            if ($territory?->payment_method_id) {
                if ($this instanceof ReturnController) {
                    if (($data['refund_mode'] ?? '') === 'Refund' && blank($data['payment_method_id'] ?? null)) {
                        $data['payment_method_id'] = $territory->payment_method_id;
                    }
                } elseif ($this->postsReceivable() && filled($data['paid_now_amount'] ?? null) && blank($data['paid_now_method_id'] ?? null)) {
                    $data['paid_now_method_id'] = $territory->payment_method_id;
                }
            }
        }
        $data['cost_center_id'] = ($data['cost_center_id'] ?? null) ?: $company->default_cost_center_id;

        $taxed = $this->isTaxed($company, $data);
        if ($taxed && blank($data['tax_template_id'] ?? null) && empty($data['taxes'])) {
            $data['tax_template_id'] = DB::table('tax_templates')->where(['company_id' => $company->id, 'tax_type' => $this->kind() === 'sales' ? 'Sales' : 'Purchase', 'is_default' => true, 'is_enabled' => true])->value('id');
        }
        if (filled($data['tax_template_id'] ?? null) && empty($data['taxes'])) {
            $data['taxes'] = DB::table('tax_template_rows')->where(['parent_type' => 'tax_template', 'parent_id' => $data['tax_template_id']])->orderBy('idx')
                ->get(['account_id', 'rate', 'description', 'included_in_price'])->map(fn ($r) => (array) $r)->all();
        }

        $listToInvoice = $listCurrency && (int) $listCurrency !== (int) $data['currency_id']
            ? $this->rate($company, (int) $listCurrency, (int) $data['currency_id'], $date) : '1';
        $rules = $this->appliesPricingRules() ? app(PricingRules::class) : null;
        $context = ['applies_to' => $this->kind() === 'sales' ? 'Selling' : 'Buying', 'company_id' => $company->id, 'date' => $date,
            'customer_id' => $this->kind() === 'sales' ? $party?->id : null, 'customer_group_id' => $this->kind() === 'sales' ? $party?->customer_group_id : null,
            'territory_id' => $this->kind() === 'sales' ? ($data['territory_id'] ?? null) : null,
            'supplier_id' => $this->kind() === 'sales' ? null : $party?->id];
        if ($rules) {
            $data['items'] = $rules->withFreeItems($data['items'] ?? [], $context);
        }
        $data['items'] = $this->withGivenFree($data['items'] ?? []);
        $items = DB::table('items')->whereIn('id', array_filter(array_column($data['items'] ?? [], 'item_id')))->get()->keyBy('id');
        $lines = [];
        foreach ($data['items'] ?? [] as $i => $row) {
            $item = $items->get($row['item_id'] ?? null);
            if (! $item) {
                $lines[] = ['amount' => '0'];

                continue;
            }
            $defaults = DB::table('item_defaults')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'company_id' => $company->id])->first();
            $row['item_name'] = $item->item_name;
            $row['uom_id'] = ($row['uom_id'] ?? null) ?: $item->stock_uom_id;
            // A returned line holds what its unit held when it was sold, even if the unit was corrected since.
            $sold = $row['_sold_factor'] ?? null;
            unset($row['_sold_factor']);
            $row['conversion_factor'] = $sold ?? ((int) $row['uom_id'] === (int) $item->stock_uom_id ? '1'
                : (string) (DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $row['uom_id']])->value('conversion_factor') ?? '1'));
            $qty = Decimal::is($row['qty'] ?? null) ? (string) $row['qty'] : '0';
            $row['stock_qty'] = bcmul($qty, $row['conversion_factor'], 6);

            // A returned line of a discounted row gives back its part of the row, not a rounded rate times the quantity.
            $rowAmount = $row['_row_amount'] ?? null;
            unset($row['_row_amount']);

            $price = $data['price_list_id'] ? app(PriceLookup::class)->rate($item->id, (int) $data['price_list_id'], (int) $row['uom_id'], $date) : null;
            $row['price_list_rate'] = $price && $listToInvoice ? TaxCalculator::round(bcmul($price['rate'], $listToInvoice, 9)) : null;
            $row = self::amountOff($row);
            if ($rules && empty($row['is_free_item'])) {
                $row = $rules->applyDiscount($row, $item, $context, $listToInvoice ?: '1');
            }
            if (Decimal::is($row['discount_percentage'] ?? null) && $row['price_list_rate'] !== null) {
                $row['rate'] = TaxCalculator::round(bcdiv(bcmul($row['price_list_rate'], bcsub('100', (string) $row['discount_percentage'], 9), 9), '100', 9));
            } elseif (Decimal::is($row['discount_amount'] ?? null) && $row['price_list_rate'] !== null) {
                // Off the row's total; the rate is what one unit comes to, which rounding can leave a little off.
                $rowAmount = bcsub(TaxCalculator::round(bcmul($qty, $row['price_list_rate'], 9)), (string) $row['discount_amount'], 3);
                $row['rate'] = bccomp($qty, '0', 9) > 0 ? self::roundEitherWay(bcdiv($rowAmount, $qty, 9)) : $row['price_list_rate'];
            } elseif (blank($row['rate'] ?? null)) {
                $row['rate'] = $row['price_list_rate'];
            }
            $row['amount'] = $rowAmount ?? (Decimal::is($row['rate'] ?? null) ? TaxCalculator::round(bcmul($qty, (string) $row['rate'], 9)) : '0.000');

            $row['warehouse_id'] = ($row['warehouse_id'] ?? null) ?: (($data['set_warehouse_id'] ?? null) ?: $defaults?->default_warehouse_id);
            $row['cost_center_id'] = ($row['cost_center_id'] ?? null) ?: $data['cost_center_id'];
            if ($field = $this->accountField()) {
                // The territory's sales account always wins, as in NLD's ERPNext (Hunar, 2026-12-14); a returned line keeps its invoice's.
                $own = $this->kind() === 'sales' && $territory?->income_account_id && blank($row['invoice_detail_id'] ?? null) ? $territory->income_account_id : null;
                $row[$field] = $own ?: (($row[$field] ?? null) ?: $this->defaultAccount($company, $item, $defaults, ! empty($data['update_stock'])));
            }
            if ($this->kind() === 'sales' && $territory?->cogs_account_id && $this->hasCogsAccount() && blank($row['invoice_detail_id'] ?? null)) {
                $row['expense_account_id'] = $territory->cogs_account_id;
            }
            $data['items'][$i] = $row;
            $lines[] = ['item_id' => $item->id, 'amount' => $row['amount']];
        }

        // A discount on the whole document (a referral code) comes off the lines in proportion, before taxes.
        $gross = array_reduce($lines, fn (string $s, $l) => bcadd($s, (string) $l['amount'], 3), '0');
        [$data, $discount] = $this->documentDiscount($data, $gross);
        $lines = self::spread($lines, $discount, $gross);
        foreach ($lines as $i => $line) {
            if (isset($data['items'][$i]) && $this->keepsDiscountShare()) {
                $data['items'][$i]['distributed_discount_amount'] = $line['share'] ?? null;
            }
        }

        $result = app(TaxCalculator::class)->compute($company, $lines, array_map(fn ($t) => [
            'account_id' => (int) ($t['account_id'] ?? 0), 'rate' => Decimal::is($t['rate'] ?? null) ? (string) $t['rate'] : '0',
            'description' => $t['description'] ?? null, 'included_in_price' => ! empty($t['included_in_price']),
        ], $data['taxes'] ?? []), $taxed);
        foreach ($data['items'] ?? [] as $i => $row) {
            $data['items'][$i]['net_amount'] = $result['lines'][$i]['net_amount'] ?? $row['amount'] ?? '0.000';
        }
        foreach ($data['taxes'] ?? [] as $t => $tax) {
            $data['taxes'][$t]['tax_amount'] = $result['taxes'][$t]['tax_amount'] ?? '0.000';
        }

        $data['total'] = $gross;
        $data['total_qty'] = array_reduce($data['items'] ?? [], fn (string $s, $r) => bcadd($s, Decimal::is($r['qty'] ?? null) ? (string) $r['qty'] : '0', 6), '0');
        $data['net_total'] = $result['net_total'];
        $data['total_taxes'] = $result['total_taxes'];
        $data['grand_total'] = $result['grand_total'];
        $data['base_grand_total'] = TaxCalculator::round(bcmul($data['grand_total'], (string) ($data['conversion_rate'] ?: '1'), 9));

        return $data;
    }

    /** Party, currency and line checks every selling and buying document shares; rowErrors() adds the document's own. */
    public function validate(array $data, ?Document $existing): void
    {
        $company = Company::query()->findOrFail($data['company_id']);
        $party = DB::table($this->partyType().'s')->find($data[$this->partyField()]);
        $errors = [];

        if ($error = $this->partyError($party, $data)) {
            $errors[$this->partyField()] = $error;
        }
        if (! Decimal::is($data['conversion_rate'] ?? null) || bccomp((string) $data['conversion_rate'], '0', 9) <= 0) {
            $errors['conversion_rate'] = __('There is no exchange rate from this currency for :date. Enter it here or under Accounting → Currency Exchange.', ['date' => Carbon::parse($data['posting_date'])->toDateString()]);
        }

        foreach ($data['items'] ?? [] as $i => $row) {
            $n = $i + 1;
            $item = DB::table('items')->find($row['item_id']);
            if (! $item) {
                continue;
            }
            $qty = (string) ($row['qty'] ?? '0');
            $uom = DB::table('uoms')->find($row['uom_id'] ?? null);
            if (! Decimal::is($row['qty'] ?? null) || bccomp($qty, '0', 6) <= 0) {
                $errors["items.{$i}.qty"] = __('Row :n: the quantity must be more than 0.', ['n' => $n]);
            } elseif ($uom && $uom->must_be_whole_number && bccomp($qty, bcadd($qty, '0', 0), 6) !== 0) {
                $errors["items.{$i}.qty"] = __('Row :n: :uom is counted in whole numbers, so the quantity can\'t have decimals.', ['n' => $n, 'uom' => $uom->uom_name]);
            }
            if ((int) ($row['uom_id'] ?? 0) !== (int) $item->stock_uom_id && blank($row['invoice_detail_id'] ?? null) && ! DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $row['uom_id'] ?? 0])->exists()) {
                $errors["items.{$i}.uom_id"] = __('Row :n: :item has no conversion for this unit. Add it under the item\'s Other Units, or use its stock unit.', ['n' => $n, 'item' => $item->item_name]);
            }
            // A missing price is only refused on submit (a draft order from a request is priced by the buyer).
            if (Decimal::is($row['rate'] ?? null) && bccomp((string) $row['rate'], '0', 3) < 0) {
                $errors["items.{$i}.rate"] = __('Row :n: the rate can\'t be negative.', ['n' => $n]);
            }
            if (Decimal::is($row['discount_percentage'] ?? null) && (bccomp((string) $row['discount_percentage'], '0', 9) < 0 || bccomp((string) $row['discount_percentage'], '100', 9) > 0)) {
                $errors["items.{$i}.discount_percentage"] = __('Row :n: a discount is a percentage from 0 to 100.', ['n' => $n]);
            }
            if (Decimal::is($row['discount_amount'] ?? null)) {
                $listPrice = $row['price_list_rate'] ?? null;
                $rowTotal = Decimal::is($listPrice) ? TaxCalculator::round(bcmul(Decimal::is($row['qty'] ?? null) ? $qty : '0', (string) $listPrice, 9)) : '0';
                $wrong = match (true) {
                    bccomp((string) $row['discount_amount'], '0', 3) < 0 => __('Row :n: the discount can\'t be negative.', ['n' => $n]),
                    Decimal::is($row['discount_percentage'] ?? null) => __('Row :n: give the discount as a percentage or as an amount, not both.', ['n' => $n]),
                    $listPrice === null => __('Row :n: :item has no price in the price list to take the discount off. Leave the discount empty and type the rate after it.', ['n' => $n, 'item' => $item->item_name]),
                    bccomp((string) $row['discount_amount'], $rowTotal, 3) > 0 && bccomp($rowTotal, '0', 3) > 0 => __('Row :n: the discount is more than the row\'s total (:total).', ['n' => $n, 'total' => Money::format($rowTotal, (int) (DB::table('currencies')->where('id', $data['currency_id'])->value('fraction_digits') ?? 0))]),
                    default => null,
                };
                if ($wrong) {
                    unset($errors["items.{$i}.rate"]); // the rate is only negative because of it
                    $errors["items.{$i}.discount_amount"] = $wrong;
                }
            }
            $errors += $this->rowErrors($i, $n, $item, $row, $data, $company);
        }

        $errors += $this->documentErrors($data, $existing);

        try {
            TaxAccounts::check($data['taxes'] ?? [], 'taxes', $company->id);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * As soon as the customer is chosen, the defaults their territory gives on save (spec §6.3, as on
     * NLD's ERPNext): its warehouse, usual discount, discount account and the customer's receivable account.
     */
    public function defaultsFor(string $field, mixed $value, array $context): array
    {
        if ($this->kind() !== 'sales' || $field !== $this->partyField() || $this instanceof ReturnController) {
            return [];
        }
        $customer = DB::table('customers')->find($value);
        $company = filled($context['company_id'] ?? null) ? Company::query()->find($context['company_id'])
            : (Company::query()->count() === 1 ? Company::query()->first() : null);
        if (! $customer || ! $company) {
            return [];
        }
        $territory = PartyAccounts::territory($company->id, $customer->territory_id ? (int) $customer->territory_id : null);
        $usual = fn (?string $v, int $scale) => $v !== null && bccomp($v, '0', $scale) > 0 ? $v : null;
        // The usual amount is in the company's currency: offered when the document will be in it too (else saving converts it).
        $list = $customer->default_price_list_id ?: PriceLookup::mainList();
        $listCurrency = $list ? DB::table('price_lists')->where('id', $list)->value('currency_id') : null;
        $inCompanyCurrency = ! $listCurrency || (int) $listCurrency === (int) $company->default_currency_id;

        // Empty ones too: a value filled for the customer chosen before is cleared.
        return [
            'set_warehouse_id' => $territory?->warehouse_id,
            ...($this->hasDocumentDiscount() ? [
                'additional_discount_percentage' => $usual($territory?->discount_percentage, 9),
                'discount_amount' => $inCompanyCurrency ? $usual($territory?->discount_amount, 3) : null,
            ] : []),
            ...($this->postsReceivable() ? [
                'receivable_account_id' => PartyAccounts::receivable($company, (int) $customer->id),
                'discount_account_id' => $territory?->discount_account_id,
            ] : []),
        ];
    }

    protected function defaultAccount(Company $company, object $item, ?object $defaults, bool $updateStock): ?int
    {
        if ($this->kind() === 'sales') {
            return $defaults?->income_account_id ?: $company->default_income_account_id;
        }
        if ($updateStock && $item->is_stock_item) {
            return $company->default_inventory_account_id;
        }

        return $defaults?->expense_account_id;
    }

    protected function rate(Company $company, int $from, int $to, string $date): ?string
    {
        try {
            return app(ExchangeRates::class)->rate($company->id, $from, $to, $date)['rate'];
        } catch (Throwable) {
            return null; // validation asks for it
        }
    }
}
