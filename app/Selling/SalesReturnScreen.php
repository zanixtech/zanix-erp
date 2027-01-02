<?php

namespace App\Selling;

use App\Accounting\Taxes\TaxCalculator;
use App\Documents\DocumentList;
use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\DamagedGoods;
use App\Inventory\StockAccounts;
use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Reports\ReportRegistry;
use App\Selling\Controllers\SalesReturnController;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the sales return's own form design shows beside the document's fields (Aga, 2027-01-02): the invoice and what
 * can still come back of it, where the money goes, why a manager must approve, and the entries submitting would post.
 * It reads only; every rule stays in SalesReturnController. Amounts are plain decimal strings; the screen groups them.
 */
final class SalesReturnScreen
{
    private const FOUND = 8;

    public function __construct(private readonly Permissions $permissions, private readonly SalesInvoiceScreen $sales) {}

    /** What stays the same while the return is typed: the payment methods and warehouses there are. */
    public function props(User $user, ?Document $document): array
    {
        $names = DataTranslations::map('warehouse', 'warehouse_name');
        $companies = $this->allowed($user, 'company');

        return [
            'methods' => $this->sales->props($user, null)['methods'],
            'warehouses' => DB::table('warehouses')->where(['is_group' => false, 'is_transit' => false, 'is_damaged' => false, 'is_enabled' => true])
                ->when($companies !== null, fn ($q) => $q->whereIn('company_id', $companies))
                ->when($this->allowed($user, 'warehouse') !== null, fn ($q) => $q->whereIn('id', $this->allowed($user, 'warehouse')))
                ->orderBy('id')->get(['id', 'warehouse_name', 'company_id'])
                ->map(fn ($w) => ['id' => (int) $w->id, 'name' => $names[(int) $w->id] ?? $w->warehouse_name, 'company' => (int) $w->company_id])->all(),
        ];
    }

    /** What follows the values on the form, as SalesReturnController::prepare left them. */
    public function info(array $data, User $user, ?Document $document): array
    {
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        $allowed = $this->allowed($user, 'company');
        if (! $company || ($allowed !== null && ! in_array($company->id, array_map('intval', $allowed), true))) {
            return [];
        }
        $rows = collect($data['items'] ?? [])->map(fn ($row) => (object) $row)->values();
        $done = $document !== null && $document->docstatus !== DocStatus::Draft;
        $noReceipt = ! empty($data['without_receipt']);
        $invoice = ! $noReceipt && filled($data['return_against_id'] ?? null) && $this->permissions->canSee($user, DocType::byName('sales_invoice'), (int) $data['return_against_id'])
            ? DB::table('sales_invoices')->where('docstatus', 1)->find($data['return_against_id']) : null;
        $currency = Currency::query()->find(($data['currency_id'] ?? null) ?: $company->default_currency_id);
        $own = Currency::query()->find($company->default_currency_id);
        $code = fn (?Currency $c) => ['id' => (int) $c?->id, 'code' => (string) $c?->code, 'digits' => (int) $c?->fraction_digits];
        $customer = filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null;

        return [
            'company' => $company->id,
            'currency' => $code($currency),
            'baseCurrency' => $code($own),
            'customer' => $customer && $this->permissions->canSee($user, DocType::byName('customer'), $customer) ? ['id' => $customer, 'name' => DB::table('customers')->where('id', $customer)->value('customer_name')] : null,
            'walkIn' => $noReceipt && ($id = SalesReturnController::walkIn($company->id)) ? DB::table('customers')->where('id', $id)->value('customer_name') : null,
            'invoice' => $invoice ? $this->invoice($invoice) : null,
            'rows' => $this->rows($rows),
            'totals' => $this->totals($rows, $data),
            'money' => $this->money($data, $invoice, $done),
            'method' => $this->usualMethod($company, $data),
            'approval' => $done ? null : $this->approval($data, $rows, $user),
            'entries' => $this->entries($company, $data, $rows, $user, $invoice, $done ? $document : null),
        ];
    }

    /** The invoice, what was paid on it, and each of its lines with what can still come back. */
    private function invoice(object $invoice): array
    {
        $lines = DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->orderBy('idx')->get();
        $units = DB::table('uoms')->whereIn('id', $lines->pluck('uom_id')->unique())->pluck('uom_name', 'id');
        $items = DB::table('items')->whereIn('id', $lines->pluck('item_id')->unique())->get(['id', 'has_serial_no', 'is_stock_item'])->keyBy('id');
        $batches = DB::table('batches')->whereIn('id', $lines->pluck('batch_id')->filter()->unique())->pluck('batch_no', 'id');
        $notes = DB::table('delivery_note_items')->whereIn('id', $lines->pluck('dn_detail_id')->filter())->pluck('warehouse_id', 'id');
        $back = DB::table('sales_return_items as r')->join('sales_returns as d', 'd.id', '=', 'r.parent_id')->where(['r.parent_type' => 'sales_return', 'd.docstatus' => 1, 'd.return_against_id' => $invoice->id])
            ->whereNotNull('r.serial_nos')->get(['r.invoice_detail_id', 'r.serial_nos'])->groupBy('invoice_detail_id');
        $off = bcadd((string) ($invoice->referral_discount ?? '0') ?: '0', (string) ($invoice->discount_amount ?? '0') ?: '0', 3);
        $kept = bccomp($off, '0', 3) > 0 && bccomp((string) $invoice->total, '0', 3) > 0 ? bcdiv(bcsub((string) $invoice->total, $off, 12), (string) $invoice->total, 12) : '1';

        $one = function (object $line) use ($units, $items, $batches, $notes, $back, $kept) {
            $gone = $back->get($line->id, collect())->flatMap(fn ($r) => BatchSerial::parse($r->serial_nos))->all();

            return ['id' => (int) $line->id, 'item' => (int) $line->item_id, 'name' => $line->item_name, 'uom' => (int) $line->uom_id, 'unit' => $units[$line->uom_id] ?? '',
                'sold' => self::plain((string) $line->qty), 'left' => self::plain(bcsub((string) $line->qty, (string) $line->returned_qty, 6)),
                'price' => self::plain(TaxCalculator::round(bcmul((string) $line->rate, $kept, 12))), 'list' => $line->price_list_rate === null ? null : self::plain((string) $line->price_list_rate),
                'batch' => $batches[$line->batch_id] ?? null, 'warehouse' => (int) ($line->warehouse_id ?? $notes[$line->dn_detail_id ?? 0] ?? 0) ?: null,
                'serial' => (bool) ($items[$line->item_id]->has_serial_no ?? false), 'serials' => array_values(array_diff(BatchSerial::parse($line->serial_nos), $gone))];
        };
        // Free lines stand with the line of the same item they were given on; others (a gift of another item) on their own.
        [$free, $paid] = $lines->partition(fn ($line) => (bool) $line->is_free_item);
        $taken = [];
        $shown = $paid->map(function (object $line) use ($free, $one, &$taken, $kept) {
            $with = $free->first(fn ($f) => (int) $f->item_id === (int) $line->item_id && ! isset($taken[$f->id]) && (empty($f->is_given_free) || bccomp((string) ($line->free_qty ?? '0') ?: '0', '0', 6) > 0));
            if ($with) {
                $taken[$with->id] = true;
            }

            return $one($line) + ['free' => $with ? $one($with) + ['charge' => $this->charge($with, $kept)] : null, 'gift' => false];
        })->concat($free->map(fn (object $line) => isset($taken[$line->id]) ? null : $one($line) + ['free' => $one($line) + ['charge' => $this->charge($line, $kept)], 'gift' => true])->filter());

        $returned = (string) DB::table('sales_returns')->where(['return_against_id' => $invoice->id, 'docstatus' => 1])->sum('grand_total');

        return ['id' => (int) $invoice->id, 'name' => $invoice->name, 'customer' => DB::table('customers')->where('id', $invoice->customer_id)->value('customer_name'),
            'date' => Carbon::parse($invoice->posting_date)->toDateString(), 'total' => self::plain((string) $invoice->grand_total), 'returned' => self::plain(bcadd($returned, '0', 3)),
            'paid' => self::plain(ReturnSettlement::paid($invoice)), 'left' => self::plain((string) $invoice->outstanding_amount), 'lines' => $shown->values()->all()];
    }

    /** What one of a free line's units costs a customer who keeps it. */
    private function charge(object $line, string $kept): ?string
    {
        $price = SalesReturnController::keptPrice($line);

        return $price === null ? null : self::plain(TaxCalculator::round(bcmul($price, $kept, 12)));
    }

    /** Each row's item, price and amount, in the order the rows were sent. */
    private function rows(Collection $rows): array
    {
        $items = $this->sales->items($rows->pluck('item_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());
        $warehouses = DB::table('warehouses')->whereIn('id', $rows->pluck('warehouse_id')->filter()->unique())->pluck('warehouse_name', 'id');

        return $rows->map(fn (object $row) => ['line' => filled($row->invoice_detail_id ?? null) ? (int) $row->invoice_detail_id : null, 'kept' => ! empty($row->is_kept),
            'item' => $items[(int) ($row->item_id ?? 0)] ?? null, 'rate' => filled($row->rate ?? null) ? self::plain((string) $row->rate) : null, 'amount' => self::plain((string) ($row->amount ?? '0') ?: '0'),
            'warehouse' => filled($row->warehouse_id ?? null) ? ['id' => (int) $row->warehouse_id, 'name' => $warehouses[$row->warehouse_id] ?? ''] : null])->all();
    }

    private function totals(Collection $rows, array $data): array
    {
        $sum = fn (Collection $of) => $of->reduce(fn (string $s, object $r) => bcadd($s, (string) ($r->amount ?? '0') ?: '0', 3), '0');
        [$kept, $goods] = $rows->partition(fn ($row) => ! empty($row->is_kept));
        $total = (string) ($data['grand_total'] ?? '0') ?: '0';

        return ['goods' => self::plain($sum($goods)), 'kept' => self::plain(bcmul($sum($kept), '-1', 3)), 'taxes' => self::plain(bcsub($total, $sum($rows), 3)), 'total' => self::plain($total)];
    }

    /** Where the money goes: as chosen, and with each order when part of the invoice was paid. */
    private function money(array $data, ?object $invoice, bool $done): array
    {
        $total = (string) ($data['grand_total'] ?? '0') ?: '0';
        $owed = $invoice ? (string) $invoice->outstanding_amount : '0';
        $split = fn (string $mode, bool $cashFirst) => ReturnSettlement::split($total, $mode, $cashFirst, $invoice);
        $now = $done ? ['applied' => (string) ($data['applied_to_invoice'] ?? '0') ?: '0', 'refunded' => (string) ($data['refunded_amount'] ?? '0') ?: '0']
            : $split((string) ($data['refund_mode'] ?? ''), ! empty($data['cash_first']));
        $plain = fn (array $part) => array_map(self::plain(...), $part);
        [$cash, $debt] = [$split('Refund', true), $split('Refund', false)];

        return $plain($now + ['credit' => bcsub(bcsub($total, $now['applied'], 3), $now['refunded'], 3), 'owed' => $owed, 'after' => bcsub($owed, $done ? '0' : $now['applied'], 3)])
            // Only a question when the two orders differ.
            + ['orders' => ! $done && $invoice && bccomp($cash['refunded'], $debt['refunded'], 3) !== 0 ? ['cash' => $plain($cash), 'debt' => $plain($debt)] : null];
    }

    /** The payment method to start with: the territory's, when it has one. */
    private function usualMethod(Company $company, array $data): ?int
    {
        $territory = filled($data['territory_id'] ?? null) ? PartyAccounts::territory($company->id, (int) $data['territory_id']) : null;

        return $territory?->payment_method_id ? (int) $territory->payment_method_id : null;
    }

    /** Why a manager must approve. A manager approves their own, but never one without a receipt (spec §6.4). */
    private function approval(array $data, Collection $rows, User $user): ?array
    {
        $approvals = app(Approvals::class);
        if ($rows->isEmpty() || (empty($data['without_receipt']) && $approvals->canApprove($user))) {
            return null;
        }
        $reasons = $approvals->needed($this->draft($data), $user, $rows);

        return $reasons ? ['reasons' => $reasons, 'key' => SalesReturnController::approvalKey($data)] : null;
    }

    /**
     * The entries in the books, in the company's currency: what was posted, or what submitting would post.
     * Only for those who may open the General Ledger, as it shows what goods cost.
     *
     * @return array{rows: list<array{account: string, debit: string, credit: string}>, posted: bool}|null
     */
    private function entries(Company $company, array $data, Collection $rows, User $user, ?object $invoice, ?Document $posted): ?array
    {
        $ledger = ReportRegistry::find('general-ledger');
        if (! $ledger || ! ReportRegistry::canOpen($user, $ledger)) {
            return null;
        }
        if ($posted) {
            $lines = DB::table('gl_entries')->where(['voucher_type' => 'sales_return', 'voucher_id' => $posted->getKey(), 'is_cancelled' => false])->orderBy('id')->get(['account_id', 'debit', 'credit'])->map(fn ($l) => (array) $l)->all();

            return ['rows' => SalesInvoiceScreen::byAccount($lines), 'posted' => true];
        }
        $rows = $rows->filter(fn ($row) => filled($row->item_id ?? null) && Decimal::is($row->qty ?? null) && filled($row->net_amount ?? null))->values();
        if ($rows->isEmpty()) {
            return ['rows' => [], 'posted' => false];
        }
        $return = $this->draft($data);
        $split = ReturnSettlement::split((string) $data['grand_total'], $data['refund_mode'] ?? null, ! empty($data['cash_first']), $invoice);
        $return->forceFill(['applied_to_invoice' => $split['applied'], 'refunded_amount' => $split['refunded']]);
        /** @var SalesReturnController $controller */
        $controller = DocType::byName('sales_return')->controllerInstance();
        [$lines] = $controller->returnLines($return, $company, $rows, collect($data['taxes'] ?? [])->map(fn ($tax) => (object) ((array) $tax + ['description' => null])));

        return ['rows' => SalesInvoiceScreen::byAccount([...$lines, ...(empty($data['update_stock']) ? [] : $this->costLines($company, $rows))]), 'posted' => false];
    }

    /** What the goods cost when they left (StockLedger posts it exactly on submit); without a receipt, what they cost now. */
    private function costLines(Company $company, Collection $rows): array
    {
        $damaged = DamagedGoods::find($company->id);
        $lines = [];
        foreach ($rows->filter(fn ($row) => empty($row->is_kept)) as $row) {
            $qty = (string) ($row->stock_qty ?? '0') ?: '0';
            $cost = '0';
            $line = filled($row->invoice_detail_id ?? null) ? DB::table('sales_invoice_items')->find($row->invoice_detail_id) : null;
            if ($line) {
                [$type, $id, $whole] = $line->dn_detail_id ?? null ? ['delivery_note', $line->dn_detail_id, DB::table('delivery_note_items')->where('id', $line->dn_detail_id)->value('stock_qty')] : ['sales_invoice', $line->id, $line->stock_qty];
                $value = (string) DB::table('stock_ledger_entries')->where(['voucher_type' => $type, 'voucher_detail_id' => $id, 'is_cancelled' => false])->where('actual_qty', '<', 0)->sum('stock_value_difference');
                $cost = bccomp((string) $whole, '0', 6) > 0 ? bcdiv(bcmul(ltrim($value, '-') ?: '0', $qty, 12), (string) $whole, 12) : '0';
            } else {
                foreach (Bundles::parts((int) $row->item_id) ?? [(int) $row->item_id => '1'] as $part => $each) {
                    $rate = DB::table('bins')->where(['item_id' => $part, 'warehouse_id' => $row->warehouse_id ?? null])->value('valuation_rate')
                        ?? DB::table('bins')->where('item_id', $part)->where('valuation_rate', '>', 0)->orderByDesc('updated_at')->value('valuation_rate') ?? '0';
                    $cost = bcadd($cost, bcmul(bcmul($qty, (string) $each, 9), (string) $rate, 9), 9);
                }
            }
            $cost = TaxCalculator::round($cost);
            $bad = Decimal::is($row->damaged_qty ?? null) && Decimal::is($row->qty ?? null) && bccomp((string) $row->qty, '0', 6) > 0
                ? TaxCalculator::round(bcdiv(bcmul($cost, (string) $row->damaged_qty, 12), (string) $row->qty, 12)) : '0';
            foreach ([[$row->warehouse_id ?? null, bcsub($cost, $bad, 3)], [$damaged, $bad]] as [$warehouse, $value]) {
                $lines[] = ['account_id' => (int) StockAccounts::of($company, $warehouse ? (int) $warehouse : null), 'debit' => $value, 'credit' => '0'];
            }
            $lines[] = ['account_id' => (int) (($row->expense_account_id ?? null) ?: $company->default_cogs_account_id), 'debit' => '0', 'credit' => $cost];
        }

        return $lines;
    }

    /**
     * Invoices for the search box: by number or customer (name, phone, code), the newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function findInvoices(string $search, User $user): array
    {
        $docType = DocType::byName('sales_invoice');
        if (trim($search) === '' || ! $this->permissions->can($user, $docType, PermissionType::Read)) {
            return [];
        }
        $found = (new DocumentList($docType, $user))->matching(trim($search), [], fn ($q, string $like) => $q->orWhereIn('sales_invoices.customer_id',
            DB::table('customers')->select('id')->where(fn ($c) => $c->where('customer_name', 'ilike', $like)->orWhere('name', 'ilike', $like)->orWhere('phone', 'ilike', $like))))
            ->where('sales_invoices.docstatus', 1)->reorder()->orderByRaw('lower(sales_invoices.name) = ? desc', [mb_strtolower(trim($search))])
            ->orderByDesc('sales_invoices.posting_date')->orderByDesc('sales_invoices.id')->limit(self::FOUND)->get();
        $customers = DB::table('customers')->whereIn('id', $found->pluck('customer_id'))->pluck('customer_name', 'id');
        $currencies = Currency::query()->whereIn('id', $found->pluck('currency_id'))->get()->keyBy('id');
        $open = DB::table('sales_invoice_items')->where('parent_type', 'sales_invoice')->whereIn('parent_id', $found->modelKeys())->whereColumn('returned_qty', '<', 'qty')
            ->groupBy('parent_id')->selectRaw('parent_id, bool_or(dn_detail_id is not null) as delivered')->get()->keyBy('parent_id');

        return $found->map(fn (Document $i) => ['id' => (int) $i->getKey(), 'name' => $i->name, 'customerId' => (int) $i->customer_id, 'customer' => $customers[$i->customer_id] ?? '', 'company' => (int) $i->company_id,
            'date' => Carbon::parse($i->posting_date)->toDateString(), 'total' => $currencies[$i->currency_id]?->code.' '.Money::exact((string) $i->grand_total, (int) $currencies[$i->currency_id]?->fraction_digits),
            'currency' => (int) $i->currency_id, 'open' => $open->has($i->getKey()), 'stock' => (bool) $i->update_stock || (bool) $open->get($i->getKey())?->delivered])->values()->all();
    }

    /** The values as a return, for the rules that read one. It is never saved. */
    private function draft(array $data): Document
    {
        $docType = DocType::byName('sales_return');

        return Document::for($docType)->forceFill(collect($data)->only($docType->dataFields()->pluck('fieldname'))->except('approval_pin')->all());
    }

    private function allowed(User $user, string $docType): ?array
    {
        return $this->permissions->allowedIds($user, DocType::byName($docType));
    }

    private static function plain(string $value): string
    {
        return SalesInvoiceScreen::plain($value);
    }
}
