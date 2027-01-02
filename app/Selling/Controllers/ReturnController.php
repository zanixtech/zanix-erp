<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Accounting\Taxes\TaxCalculator;
use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\StockLedger;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\Document;
use App\Selling\Credits;
use App\Selling\PartyAccounts;
use App\Selling\ReturnSettlement;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns (spec §6.3): goods back against an invoice, at its prices and
 * taxes and its exchange rate, never more than was invoiced. Settled as
 * credit on the party's account (lowering what is still owed on that invoice
 * first) or as a refund paid now.
 */
abstract class ReturnController extends TransactionController
{
    public function __construct(
        protected readonly DocumentService $documents,
        protected readonly GeneralLedger $ledger,
        protected readonly StockLedger $stock,
    ) {}

    /** The ledger lines (and stock) for the submitted return. */
    abstract protected function post(Document $return, Company $company, ?object $invoice): void;

    protected function appliesPricingRules(): bool
    {
        return false;
    }

    protected function invoiceType(): string
    {
        return $this->kind().'_invoice';
    }

    /** The line's account: copied from the invoice line, or (without a receipt) the usual sales or expense account. */
    protected function accountField(): ?string
    {
        return 'account_id';
    }

    protected function invoiceAccountField(): string
    {
        return $this->kind() === 'sales' ? 'income_account_id' : 'expense_account_id';
    }

    protected function keepsTerritory(): bool
    {
        return true;
    }

    public function prepare(array $data): array
    {
        $invoice = filled($data['return_against_id'] ?? null) ? DB::table($this->invoiceType().'s')->find($data['return_against_id']) : null;
        if ($invoice) {
            // A return is priced like its invoice, in its currency and at its rate.
            foreach (['company_id', $this->partyField(), 'currency_id', 'conversion_rate', 'price_list_id', 'tax_template_id', 'cost_center_id'] as $field) {
                $data[$field] = $invoice->{$field};
            }
            if ($this->kind() === 'sales') {
                $data['territory_id'] = ($data['territory_id'] ?? null) ?: $invoice->territory_id; // the sale's territory, so returns come off it
                // Back to the account the invoice was posted to; its discount comes back from where it was booked.
                $data['receivable_account_id'] = $invoice->receivable_account_id;
                $data['discount_account_id'] = $invoice->discount_account_id;
            }
            if (empty($data['taxes'])) {
                $data['taxes'] = DB::table('invoice_taxes')->where(['parent_type' => $this->invoiceType(), 'parent_id' => $invoice->id])->orderBy('idx')
                    ->get(['account_id', 'rate', 'description', 'included_in_price'])->map(fn ($t) => (array) $t)->all();
            }
            // A discount the invoice took off its whole total (its discount, a referral code) is taken back with each line.
            $off = bcadd((string) ($invoice->referral_discount ?? '0'), (string) ($invoice->discount_amount ?? '0'), 3);
            $kept = bccomp($off, '0', 3) > 0 && bccomp((string) $invoice->total, '0', 3) > 0
                ? bcdiv(bcsub((string) $invoice->total, $off, 12), (string) $invoice->total, 12) : '1';
            foreach ($data['items'] ?? [] as $i => $row) {
                $line = filled($row['invoice_detail_id'] ?? null) ? DB::table($this->invoiceType().'_items')->find($row['invoice_detail_id']) : null;
                if ($line) {
                    if ($this->kind() === 'sales' && ! empty($row['is_kept'])) {
                        $data['items'][$i] = $this->keptRow($row, $line, $kept);

                        continue;
                    }
                    // A discount off the row can leave a rate that doesn't multiply back to the row's amount: its part is given back instead.
                    $part = fn (string $of): ?string => Decimal::is($line->discount_amount ?? null) && bccomp((string) $line->discount_amount, '0', 3) > 0 && Decimal::is($row['qty'] ?? null)
                        ? self::part($line, (string) $row['qty'], $of) : null;
                    $data['items'][$i] = array_merge($row, ['_row_amount' => $part($kept)], [
                        'item_id' => $line->item_id, 'uom_id' => $line->uom_id, '_sold_factor' => $line->conversion_factor === null ? null : (string) $line->conversion_factor, 'rate' => TaxCalculator::round(bcmul((string) $line->rate, $kept, 12)), 'discount_percentage' => null,
                        'account_id' => $line->{$this->invoiceAccountField()}, 'cost_center_id' => $line->cost_center_id, 'is_free_item' => (bool) ($line->is_free_item ?? false),
                        ...($this->kind() === 'sales' ? ['expense_account_id' => $line->expense_account_id, '_invoice_amount' => $part('1') ?? TaxCalculator::round(bcmul(Decimal::is($row['qty'] ?? null) ? (string) $row['qty'] : '0', (string) $line->rate, 9))] : []),
                        'warehouse_id' => ($row['warehouse_id'] ?? null) ?: (($data['set_warehouse_id'] ?? null) ?: ($line->warehouse_id ?? $this->leftFrom($line))),
                        'batch_id' => ($row['batch_id'] ?? null) ?: $line->batch_id,
                    ]);
                }
            }
        }

        if ($this->kind() === 'sales' && ! $invoice) {
            $customer = filled($data['customer_id'] ?? null) && filled($data['company_id'] ?? null) ? (int) $data['customer_id'] : null;
            $data['receivable_account_id'] = $customer ? PartyAccounts::receivable(Company::query()->findOrFail($data['company_id']), $customer) : null;
            $data['discount_account_id'] = null;
        }
        $data = $this->prepareLines($data);

        // Each line's share of the invoice discount: what it was sold for before the discount, less what comes back.
        foreach ($data['items'] ?? [] as $i => $row) {
            $before = $row['_invoice_amount'] ?? null;
            unset($data['items'][$i]['_invoice_amount']);
            if ($this->kind() === 'sales') {
                $data['items'][$i]['distributed_discount_amount'] = $before !== null && filled($data['discount_account_id'] ?? null)
                    ? bcsub($before, (string) ($row['amount'] ?? '0'), 3) : null;
            }
        }

        return $data;
    }

    /** The warehouse of the delivery note goods left on, when the invoice itself took nothing out of stock. */
    private function leftFrom(object $line): ?int
    {
        $id = ($line->dn_detail_id ?? null) ? DB::table('delivery_note_items')->where('id', $line->dn_detail_id)->value('warehouse_id') : null;

        return $id ? (int) $id : null;
    }

    /** Free goods the customer keeps and pays for (sales returns only): a row that takes its price off the return. */
    protected function keptRow(array $row, object $line, string $kept): array
    {
        return $row;
    }

    /**
     * What a quantity of an invoice line gives back of its amount ($kept: what the invoice's own discount left of it).
     * Counted on from what was returned before, so returning it piece by piece gives back exactly the whole.
     */
    private static function part(object $line, string $qty, string $kept): string
    {
        $sold = (string) $line->qty;
        $before = (string) ($line->returned_qty ?? '0');
        $upTo = fn (string $n) => bccomp($sold, '0', 9) > 0 ? TaxCalculator::round(bcdiv(bcmul(bcmul((string) $line->amount, $kept, 12), $n, 12), $sold, 12)) : '0.000';

        return bcsub($upTo(bcadd($before, $qty, 9)), $upTo($before), 3);
    }

    /** A return gives back the tax its invoice charged, and only that, whatever the company's switch says today. */
    protected function isTaxed(Company $company, array $data): bool
    {
        $charged = filled($data['return_against_id'] ?? null) ? DB::table($this->invoiceType().'s')->where('id', $data['return_against_id'])->value('total_taxes') : null;

        return $charged === null ? parent::isTaxed($company, $data) : bccomp((string) $charged, '0', 3) !== 0;
    }

    protected function keepsDiscountShare(): bool
    {
        return false; // worked out from the invoice in prepare()
    }

    protected function hasCogsAccount(): bool
    {
        return $this->kind() === 'sales';
    }

    /** A sales return without a receipt (spec §6.4): no invoice to follow, priced at today's prices. */
    protected function withoutReceipt(array|Document $data): bool
    {
        return $this->kind() === 'sales' && ! empty(is_array($data) ? ($data['without_receipt'] ?? null) : $data->without_receipt);
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        if ($this->withoutReceipt($data)) {
            return $this->noReceiptErrors($data);
        }
        $invoice = DB::table($this->invoiceType().'s')->find($data['return_against_id'] ?? null);
        if (! $invoice || (int) $invoice->docstatus !== 1 || (int) $invoice->company_id !== (int) $data['company_id']) {
            return ['return_against_id' => __('Choose a submitted invoice of this company.')];
        }

        $errors = [];
        $taken = []; // by the rows above: free goods can come back on one row and be paid for on another
        foreach ($data['items'] ?? [] as $i => $row) {
            $line = DB::table($this->invoiceType().'_items')->find($row['invoice_detail_id'] ?? null);
            if (! $line || (int) $line->parent_id !== (int) $invoice->id) {
                $errors["items.{$i}.item_id"] = __('Row :n: only lines of :name can be returned. Use "Make Return" on the invoice.', ['n' => $i + 1, 'name' => $invoice->name]);

                continue;
            }
            $left = bcsub(bcsub((string) $line->qty, (string) $line->returned_qty, 6), $taken[$line->id] ?? '0', 6);
            $taken[$line->id] = bcadd($taken[$line->id] ?? '0', Decimal::is($row['qty'] ?? null) ? (string) $row['qty'] : '0', 6);
            if (Decimal::is($row['qty'] ?? null) && bccomp((string) $row['qty'], $left, 6) > 0) {
                $errors["items.{$i}.qty"] = __('Row :n: only :left can still be returned (:sold on the invoice).', ['n' => $i + 1, 'left' => rtrim(rtrim($left, '0'), '.') ?: '0', 'sold' => rtrim(rtrim((string) $line->qty, '0'), '.')]);
            }
        }
        if (($data['refund_mode'] ?? '') === 'Refund') {
            $method = DB::table('payment_methods')->find($data['payment_method_id'] ?? null);
            if (! $method || (int) $method->company_id !== (int) $data['company_id'] || ! $method->is_enabled) {
                $errors['payment_method_id'] = __('Choose how the money is refunded (a payment method of this company).');
            } elseif ($error = $this->refundCurrencyError($method, $data)) {
                $errors['payment_method_id'] = $error;
            }
        }

        return $errors;
    }

    /** The refund is posted in the return's currency: the method's cash or bank account must be in it too. */
    private function refundCurrencyError(object $method, array $data): ?string
    {
        $company = Company::query()->find($data['company_id']);
        $accountCurrency = DB::table('accounts')->where('id', $method->account_id)->value('account_currency_id') ?: $company?->default_currency_id;
        $returnCurrency = filled($data['currency_id'] ?? null) ? (int) $data['currency_id'] : (int) $company?->default_currency_id;

        return (int) $accountCurrency !== $returnCurrency
            ? __(':method is in another currency than the return. Choose a method in the return\'s currency, or give credit on account.', ['method' => $method->method_name]) : null;
    }

    private function noReceiptErrors(array $data): array
    {
        $errors = filled($data['return_against_id'] ?? null) ? ['without_receipt' => __('A return with its invoice has a receipt: untick "Without Receipt".')] : [];
        foreach ($data['items'] ?? [] as $i => $row) {
            if (DB::table('items')->where('id', $row['item_id'] ?? 0)->value('has_batch_no')) {
                $errors["items.{$i}.item_id"] = __('Row :n: a batch item needs its receipt, to know which batch comes back.', ['n' => $i + 1]);
            }
        }
        if (($data['refund_mode'] ?? '') === 'Refund') {
            $method = DB::table('payment_methods')->find($data['payment_method_id'] ?? null);
            if (! $method || (int) $method->company_id !== (int) $data['company_id'] || ! $method->is_enabled) {
                $errors['payment_method_id'] = __('Choose how the money is refunded (a payment method of this company).');
            } elseif ($error = $this->refundCurrencyError($method, $data)) {
                $errors['payment_method_id'] = $error;
            }
        }

        return $errors;
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        $isBundle = $this->kind() === 'sales' && blank($row['invoice_detail_id'] ?? null) && Bundles::is((int) $item->id);
        if (empty($data['update_stock']) || (! $item->is_stock_item && ! $isBundle)) {
            return [];
        }
        if ($this->allDamaged($row)) {
            $warehouse = (object) ['id' => null]; // all of it goes to the damaged goods
        } elseif (! ($warehouse = DB::table('warehouses')->find($row['warehouse_id'] ?? null)) || (int) $warehouse->company_id !== $company->id || $warehouse->is_group || $warehouse->is_transit) {
            return ["items.{$i}.warehouse_id" => __('Row :n: choose the warehouse (or one above the table).', ['n' => $n])];
        }

        return $isBundle ? [] : app(BatchSerial::class)->rowErrors("items.{$i}", $n, $item, $row + [
            'qty_in_stock_unit' => $row['stock_qty'] ?? '0', 'from_warehouse_id' => $this->kind() === 'sales' ? null : $warehouse->id,
        ], Carbon::parse($data['posting_date'])->toDateString());
    }

    /** Whether every one of the row came back damaged (sales returns). */
    protected function allDamaged(array $row): bool
    {
        return $this->kind() === 'sales' && Decimal::is($row['damaged_qty'] ?? null) && Decimal::is($row['qty'] ?? null)
            && bccomp((string) $row['damaged_qty'], '0', 6) > 0 && bccomp((string) $row['damaged_qty'], (string) $row['qty'], 6) >= 0;
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $invoice = DB::table($this->invoiceType().'s')->where('id', $document->return_against_id)->lockForUpdate()->first();

        foreach ($invoice ? $this->documents->rows($document, 'items') : [] as $row) {
            $line = DB::table($this->invoiceType().'_items')->where('id', $row->invoice_detail_id)->lockForUpdate()->first();
            $returned = bcadd((string) $line->returned_qty, (string) $row->qty, 6);
            if (bccomp($returned, (string) $line->qty, 6) > 0) {
                throw ValidationException::withMessages(['items' => __(':item: more would be returned than was invoiced. Another return may have been made meanwhile.', ['item' => $row->item_name])]);
            }
            DB::table($this->invoiceType().'_items')->where('id', $line->id)->update(['returned_qty' => $returned]);
        }

        // What comes back lowers what is still owed on the invoice first; the rest stays as credit on the account,
        // or, refunded, is paid back: never more cash than was paid (a sale on account owes less instead).
        // Of a purchase, the tax withheld on the invoice: its share comes back too, and isn't owed by the supplier.
        $document->setAttribute('withheld_share', $this->withheldShare($document, $invoice));
        $comesBack = bcsub((string) $document->grand_total, (string) $document->withheld_share, 3);
        ['applied' => $applied, 'refunded' => $refunded] = ReturnSettlement::split($comesBack, $document->refund_mode, $this->kind() === 'sales' && $document->cash_first, $invoice, (int) $document->getKey());
        $document->setAttribute('applied_to_invoice', $applied);
        $this->kind() === 'sales' && $document->setAttribute('refunded_amount', $refunded);

        $this->post($document, $company, $invoice);
        $invoice && $this->settleInvoice($invoice, $applied);
        DB::table($this->kind().'_returns')->where('id', $document->getKey())->update(['applied_to_invoice' => $applied, 'status' => 'Submitted']
            + ($this->kind() === 'purchase' ? ['withheld_share' => $document->withheld_share] : ['refunded_amount' => $refunded]));
    }

    public function onCancel(Document $document): void
    {
        $invoice = DB::table($this->invoiceType().'s')->where('id', $document->return_against_id)->lockForUpdate()->first();
        foreach ($invoice ? $this->documents->rows($document, 'items') : [] as $row) {
            DB::table($this->invoiceType().'_items')->where('id', $row->invoice_detail_id)->decrement('returned_qty', (float) $row->qty);
        }
        if ($document->update_stock) {
            $this->stock->cancel($document);
            app(BatchSerial::class)->cancel(DB::table('stock_ledger_entries')->where(['voucher_type' => $this->kind().'_return', 'voucher_id' => $document->getKey()])->pluck('id')->all());
        }
        $this->ledger->reverse($document, auth()->user());
        $invoice && $this->settleInvoice($invoice, bcmul((string) $document->applied_to_invoice, '-1', 3));
        app(Credits::class)->releaseSource($this->kind().'_return', (int) $document->getKey());
        DB::table($this->kind().'_returns')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    private function settleInvoice(object $invoice, string $applied): void
    {
        if (bccomp($applied, '0', 3) === 0) {
            return;
        }
        $outstanding = bcsub((string) $invoice->outstanding_amount, $applied, 3);
        $full = bcsub((string) $invoice->grand_total, (string) $invoice->withholding_amount, 3);
        DB::table($this->invoiceType().'s')->where('id', $invoice->id)->update(['outstanding_amount' => $outstanding, 'status' => match (true) {
            bccomp($outstanding, '0', 3) <= 0 => 'Paid', bccomp($outstanding, $full, 3) < 0 => 'Partly Paid', default => 'Unpaid',
        }]);
        PaymentEntryController::refreshSchedule($this->invoiceType(), (int) $invoice->id, $outstanding);
    }

    protected function base(string $amount, Document $return): string
    {
        return TaxCalculator::round(bcmul($amount, (string) $return->conversion_rate, 9));
    }

    /** The returned share of the tax withheld on a purchase invoice (in its currency), in proportion to the goods coming back. */
    protected function withheldShare(Document $return, ?object $invoice): string
    {
        if ($this->kind() !== 'purchase' || ! $invoice || bccomp((string) $invoice->withholding_amount, '0', 3) <= 0 || bccomp((string) $invoice->net_total, '0', 3) <= 0) {
            return '0.000';
        }

        return TaxCalculator::round(bcdiv(bcmul((string) $invoice->withholding_amount, (string) $return->net_total, 12), (string) $invoice->net_total, 12));
    }

    /** The refund leg: money paid back now (sales) or received back (purchases). */
    protected function refundLines(Document $return, Company $company, string $total, array $party, string $partyAccount): array
    {
        if ($return->refund_mode !== 'Refund') {
            return [];
        }
        $account = (int) DB::table('payment_methods')->where('id', $return->payment_method_id)->value('account_id');
        $sales = $this->kind() === 'sales';
        // The part that lowered what the invoice still owes isn't paid back.
        $applied = (string) ($return->applied_to_invoice ?? '0');
        if (bccomp($applied, '0', 3) > 0) {
            $comesBack = bcsub((string) $return->grand_total, (string) ($return->withheld_share ?? '0'), 3);
            $total = bcsub($total, bccomp($applied, $comesBack, 3) >= 0 ? $total : $this->base($applied, $return), 3);
        }
        // Less was paid than comes back: what is over stays as credit on the account.
        if ($sales && bccomp(bcadd($applied, (string) $return->refunded_amount, 3), (string) $return->grand_total, 3) < 0) {
            $total = $this->base((string) $return->refunded_amount, $return);
        }
        if (bccomp($total, '0', 3) <= 0) {
            return [];
        }

        return [
            ['account_id' => (int) $partyAccount, 'debit' => $sales ? $total : '0', 'credit' => $sales ? '0' : $total, 'cost_center_id' => $return->cost_center_id, 'remarks' => __('Refund')] + $party,
            ['account_id' => $account, 'debit' => $sales ? '0' : $total, 'credit' => $sales ? $total : '0', 'cost_center_id' => $return->cost_center_id, 'remarks' => __('Refund')],
        ];
    }

    /** A returned line is priced after the invoice's discount already: its amount is what comes back. */
    protected function afterDiscount(object $row, string $share): string
    {
        return (string) $row->amount;
    }
}
