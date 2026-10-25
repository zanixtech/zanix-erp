<?php

namespace App\Selling\Controllers;

use App\Accounting\ExchangeRates;
use App\Accounting\GeneralLedger;
use App\Accounting\Taxes\TaxAccounts;
use App\Accounting\Taxes\TaxCalculator;
use App\Inventory\BatchSerial;
use App\Inventory\StockLedger;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Selling\PriceLookup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What sales and purchase invoices share (spec §6.3): lines priced from the
 * price list in the invoice currency, taxes from the template, payment terms
 * into a schedule and due date, and, with "Update Stock", the stock movement
 * (the invoice does the skipped delivery's or receipt's job). Amounts are kept
 * exact to 3 decimals; the ledger is posted in the company's currency.
 */
abstract class InvoiceController extends DocumentController
{
    /** sales or purchase */
    abstract protected function kind(): string;

    abstract protected function partyField(): string;

    abstract protected function partyType(): string;

    abstract protected function accountField(): string;

    /** The ledger lines and stock moves for the submitted invoice. */
    abstract protected function post(Document $invoice, Company $company): void;

    public function __construct(
        protected readonly DocumentService $documents,
        protected readonly GeneralLedger $ledger,
        protected readonly StockLedger $stock,
        protected readonly TaxCalculator $taxes,
        protected readonly PriceLookup $prices,
    ) {}

    public function prepare(array $data): array
    {
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        $party = filled($data[$this->partyField()] ?? null) ? DB::table($this->partyType().'s')->find($data[$this->partyField()]) : null;
        if (! $company) {
            return $data;
        }
        $date = Carbon::parse($data['posting_date'] ?? now())->toDateString();

        $data['price_list_id'] = ($data['price_list_id'] ?? null) ?: ($party?->default_price_list_id
            ?: DB::table('price_lists')->where([$this->kind() === 'sales' ? 'selling' : 'buying' => true, 'is_enabled' => true])->orderBy('id')->value('id'));
        $listCurrency = DB::table('price_lists')->where('id', $data['price_list_id'])->value('currency_id');
        $data['currency_id'] = ($data['currency_id'] ?? null) ?: ($listCurrency ?? $company->default_currency_id);
        if ((int) $data['currency_id'] === (int) $company->default_currency_id) {
            $data['conversion_rate'] = '1';
        } elseif (blank($data['conversion_rate'] ?? null)) {
            $data['conversion_rate'] = $this->rate($company, (int) $data['currency_id'], (int) $company->default_currency_id, $date);
        }
        $data['payment_terms_template_id'] = ($data['payment_terms_template_id'] ?? null) ?: $party?->payment_terms_template_id;
        $data['cost_center_id'] = ($data['cost_center_id'] ?? null) ?: $company->default_cost_center_id;

        if ($company->taxes_enabled && blank($data['tax_template_id'] ?? null) && empty($data['taxes'])) {
            $data['tax_template_id'] = DB::table('tax_templates')->where(['company_id' => $company->id, 'tax_type' => $this->kind() === 'sales' ? 'Sales' : 'Purchase', 'is_default' => true, 'is_enabled' => true])->value('id');
        }
        if (filled($data['tax_template_id'] ?? null) && empty($data['taxes'])) {
            $data['taxes'] = DB::table('tax_template_rows')->where(['parent_type' => 'tax_template', 'parent_id' => $data['tax_template_id']])->orderBy('idx')
                ->get(['account_id', 'rate', 'description', 'included_in_price'])->map(fn ($r) => (array) $r)->all();
        }

        $listToInvoice = $listCurrency && (int) $listCurrency !== (int) $data['currency_id']
            ? $this->rate($company, (int) $listCurrency, (int) $data['currency_id'], $date) : '1';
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
            $row['conversion_factor'] = (int) $row['uom_id'] === (int) $item->stock_uom_id ? '1'
                : (string) (DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $row['uom_id']])->value('conversion_factor') ?? '1');
            $qty = is_numeric($row['qty'] ?? null) ? (string) $row['qty'] : '0';
            $row['stock_qty'] = bcmul($qty, $row['conversion_factor'], 6);

            $price = $data['price_list_id'] ? $this->prices->rate($item->id, (int) $data['price_list_id'], (int) $row['uom_id'], $date) : null;
            $row['price_list_rate'] = $price && $listToInvoice ? TaxCalculator::round(bcmul($price['rate'], $listToInvoice, 9)) : null;
            if (is_numeric($row['discount_percentage'] ?? null) && $row['price_list_rate'] !== null) {
                $row['rate'] = TaxCalculator::round(bcdiv(bcmul($row['price_list_rate'], bcsub('100', (string) $row['discount_percentage'], 9), 9), '100', 9));
            } elseif (blank($row['rate'] ?? null)) {
                $row['rate'] = $row['price_list_rate'];
            }
            $row['amount'] = is_numeric($row['rate'] ?? null) ? TaxCalculator::round(bcmul($qty, (string) $row['rate'], 9)) : '0.000';

            $row['warehouse_id'] = ($row['warehouse_id'] ?? null) ?: (($data['set_warehouse_id'] ?? null) ?: $defaults?->default_warehouse_id);
            $row['cost_center_id'] = ($row['cost_center_id'] ?? null) ?: $data['cost_center_id'];
            $row[$this->accountField()] = ($row[$this->accountField()] ?? null) ?: $this->defaultAccount($company, $item, $defaults, ! empty($data['update_stock']));
            $data['items'][$i] = $row;
            $lines[] = ['item_id' => $item->id, 'amount' => $row['amount']];
        }

        $result = $this->taxes->compute($company, $lines, array_map(fn ($t) => [
            'account_id' => (int) ($t['account_id'] ?? 0), 'rate' => is_numeric($t['rate'] ?? null) ? (string) $t['rate'] : '0',
            'description' => $t['description'] ?? null, 'included_in_price' => ! empty($t['included_in_price']),
        ], $data['taxes'] ?? []));
        foreach ($data['items'] ?? [] as $i => $row) {
            $data['items'][$i]['net_amount'] = $result['lines'][$i]['net_amount'] ?? $row['amount'] ?? '0.000';
        }
        foreach ($data['taxes'] ?? [] as $t => $tax) {
            $data['taxes'][$t]['tax_amount'] = $result['taxes'][$t]['tax_amount'] ?? '0.000';
        }

        $data['total'] = array_reduce($lines, fn (string $s, $l) => bcadd($s, (string) $l['amount'], 3), '0');
        $data['total_qty'] = array_reduce($data['items'] ?? [], fn (string $s, $r) => bcadd($s, is_numeric($r['qty'] ?? null) ? (string) $r['qty'] : '0', 6), '0');
        $data['net_total'] = $result['net_total'];
        $data['total_taxes'] = $result['total_taxes'];
        $data['grand_total'] = $result['grand_total'];
        $data['withholding_amount'] = $this->withholding($company, $party, $result['net_total']);
        $data['base_grand_total'] = TaxCalculator::round(bcmul($data['grand_total'], (string) ($data['conversion_rate'] ?: '1'), 9));
        $data['outstanding_amount'] = bcsub($data['grand_total'], $data['withholding_amount'], 3);
        $data['status'] = 'Draft';

        $data['payment_schedule'] = $this->schedule($data, $date);
        if ($data['payment_schedule'] && (filled($data['payment_terms_template_id'] ?? null) || blank($data['due_date'] ?? null))) {
            $data['due_date'] = end($data['payment_schedule'])['due_date'];
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $company = Company::query()->findOrFail($data['company_id']);
        $party = DB::table($this->partyType().'s')->find($data[$this->partyField()]);
        $errors = [];

        if (! $party || ! $party->is_enabled) {
            $errors[$this->partyField()] = __('Choose an enabled :party.', ['party' => __($this->partyType())]);
        }
        if (! is_numeric($data['conversion_rate'] ?? null) || bccomp((string) $data['conversion_rate'], '0', 9) <= 0) {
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
            if (! is_numeric($row['qty'] ?? null) || bccomp($qty, '0', 6) <= 0) {
                $errors["items.{$i}.qty"] = __('Row :n: the quantity must be more than 0.', ['n' => $n]);
            } elseif ($uom && $uom->must_be_whole_number && bccomp($qty, bcadd($qty, '0', 0), 6) !== 0) {
                $errors["items.{$i}.qty"] = __('Row :n: :uom is counted in whole numbers, so the quantity can\'t have decimals.', ['n' => $n, 'uom' => $uom->uom_name]);
            }
            if ((int) ($row['uom_id'] ?? 0) !== (int) $item->stock_uom_id && ! DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $row['uom_id'] ?? 0])->exists()) {
                $errors["items.{$i}.uom_id"] = __('Row :n: :item has no conversion for this unit. Add it under the item\'s Other Units, or use its stock unit.', ['n' => $n, 'item' => $item->item_name]);
            }
            if (! is_numeric($row['rate'] ?? null)) {
                $errors["items.{$i}.rate"] = __('Row :n: :item has no price in this price list. Enter the rate.', ['n' => $n, 'item' => $item->item_name]);
            } elseif (bccomp((string) $row['rate'], '0', 3) < 0) {
                $errors["items.{$i}.rate"] = __('Row :n: the rate can\'t be negative.', ['n' => $n]);
            }
            if (is_numeric($row['discount_percentage'] ?? null) && (bccomp((string) $row['discount_percentage'], '0', 9) < 0 || bccomp((string) $row['discount_percentage'], '100', 9) > 0)) {
                $errors["items.{$i}.discount_percentage"] = __('Row :n: a discount is a percentage from 0 to 100.', ['n' => $n]);
            }
            $account = Account::query()->find($row[$this->accountField()] ?? null);
            if (! $account || $account->company_id !== $company->id || $account->is_group) {
                $errors["items.{$i}.{$this->accountField()}"] = $this->kind() === 'sales'
                    ? __('Row :n: choose the sales account, or set one on the company or the item.', ['n' => $n])
                    : __('Row :n: choose the expense account, or set one on the item\'s defaults.', ['n' => $n]);
            }

            if ($this->movesStock($item, $data)) {
                $warehouse = DB::table('warehouses')->find($row['warehouse_id'] ?? null);
                if (! $warehouse || (int) $warehouse->company_id !== $company->id || $warehouse->is_group || $warehouse->is_transit) {
                    $errors["items.{$i}.warehouse_id"] = __('Row :n: choose the warehouse (or one above the table).', ['n' => $n]);
                } elseif (! isset($errors["items.{$i}.qty"]) && ! $this->isBundle($item->id)) {
                    $errors += app(BatchSerial::class)->rowErrors("items.{$i}", $n, $item, $row + [
                        'qty_in_stock_unit' => $row['stock_qty'] ?? '0', 'from_warehouse_id' => $this->kind() === 'sales' ? $warehouse->id : null,
                    ], Carbon::parse($data['posting_date'])->toDateString());
                }
            } elseif ($item->is_stock_item && empty($data['update_stock'])) {
                $errors["items.{$i}.item_id"] = $this->kind() === 'sales'
                    ? __('Row :n: :item keeps stock. Tick "Update Stock" so this invoice takes it out of stock.', ['n' => $n, 'item' => $item->item_name])
                    : __('Row :n: :item keeps stock. Tick "Update Stock" so this invoice adds it to stock.', ['n' => $n, 'item' => $item->item_name]);
            }
        }

        try {
            TaxAccounts::check($data['taxes'] ?? [], 'taxes', $company->id);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $account = $this->kind() === 'sales' ? $company->default_receivable_account_id : $company->default_payable_account_id;
        if (! $account) {
            throw ValidationException::withMessages(['company_id' => $this->kind() === 'sales'
                ? __('Set the company\'s receivable account (Setup → Company → Selling and Buying) first.')
                : __('Set the company\'s payable account (Setup → Company → Selling and Buying) first.')]);
        }
        if ($document->update_stock && ! $company->default_inventory_account_id) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock account (Setup → Company → Stock) before moving stock, so its value can be posted.')]);
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $this->post($document, $company);
        DB::table($this->kind().'_invoices')->where('id', $document->getKey())->update(['status' => 'Unpaid']);
    }

    public function beforeCancel(Document $document): void
    {
        $payments = DB::table('payment_entry_references')->join('payment_entries', 'payment_entries.id', '=', 'payment_entry_references.parent_id')
            ->where(['payment_entry_references.parent_type' => 'payment_entry', 'payment_entry_references.reference_type' => $this->kind().'_invoice',
                'payment_entry_references.reference_id' => $document->getKey(), 'payment_entries.docstatus' => 1])
            ->pluck('payment_entries.name')->unique();
        if ($payments->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('Payments are allocated to this invoice (:names). Cancel them first.', ['names' => $payments->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        if ($document->update_stock) {
            $this->stock->cancel($document);
            $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => $this->kind().'_invoice', 'voucher_id' => $document->getKey()]);
            app(BatchSerial::class)->cancel((clone $sles)->pluck('id')->all());
        }
        $this->ledger->reverse($document, auth()->user());
        DB::table($this->kind().'_invoices')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    protected function movesStock(object $item, array|Document $invoice): bool
    {
        $update = is_array($invoice) ? ! empty($invoice['update_stock']) : (bool) $invoice->update_stock;

        return $update && ($item->is_stock_item || $this->isBundle((int) $item->id));
    }

    protected function isBundle(int $itemId): bool
    {
        return DB::table('product_bundles')->where(['item_id' => $itemId, 'is_enabled' => true])->exists();
    }

    /** Amount in the company's currency. */
    protected function base(string $amount, Document $invoice): string
    {
        return TaxCalculator::round(bcmul($amount, (string) $invoice->conversion_rate, 9));
    }

    /** Serial movements of the invoice's stock rows, then no batch below zero (spec §6.2). */
    protected function recordBatchesAndSerials(Document $invoice): void
    {
        $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => $this->kind().'_invoice', 'voucher_id' => $invoice->getKey(), 'is_cancelled' => false])->orderBy('id')->get();
        foreach ($this->documents->rows($invoice, 'items') as $row) {
            if ($serials = BatchSerial::parse($row->serial_nos)) {
                foreach ($sles->where('voucher_detail_id', $row->getKey()) as $sle) {
                    app(BatchSerial::class)->move($sle, $serials, (int) $row->item_id, $row->batch_id ? (int) $row->batch_id : null);
                }
            }
        }
        foreach ($sles->whereNotNull('batch_id')->unique(fn ($s) => $s->batch_id.'-'.$s->warehouse_id) as $pair) {
            if ($short = app(BatchSerial::class)->firstShortage((int) $pair->batch_id, (int) $pair->warehouse_id)) {
                throw ValidationException::withMessages(['items' => __('Batch :batch would go below zero in :warehouse on :date (after :voucher).', [
                    'batch' => DB::table('batches')->where('id', $pair->batch_id)->value('batch_no'), 'warehouse' => DB::table('warehouses')->where('id', $pair->warehouse_id)->value('warehouse_name'),
                    'date' => $short['date'], 'voucher' => $short['voucher'],
                ])]);
            }
        }
    }

    private function defaultAccount(Company $company, object $item, ?object $defaults, bool $updateStock): ?int
    {
        if ($this->kind() === 'sales') {
            return $defaults?->income_account_id ?: $company->default_income_account_id;
        }
        if ($updateStock && $item->is_stock_item) {
            return $company->default_inventory_account_id;
        }

        return $defaults?->expense_account_id;
    }

    private function withholding(Company $company, ?object $party, string $netTotal): string
    {
        if ($this->kind() !== 'purchase' || ! $party?->tax_withholding_category_id) {
            return '0.000';
        }
        $category = DB::table('tax_withholding_categories')->where(['id' => $party->tax_withholding_category_id, 'company_id' => $company->id])->first();

        return $category ? TaxCalculator::round(bcdiv(bcmul($netTotal, (string) $category->rate, 9), '100', 9)) : '0.000';
    }

    /** @return list<array{due_date: string, invoice_portion: string, payment_amount: string, outstanding: string}> */
    private function schedule(array $data, string $date): array
    {
        $payable = $data['outstanding_amount'];
        $terms = filled($data['payment_terms_template_id'] ?? null)
            ? DB::table('payment_terms')->where(['parent_type' => 'payment_terms_template', 'parent_id' => $data['payment_terms_template_id']])->orderBy('idx')->get()
            : collect();
        if ($terms->isEmpty()) {
            $due = filled($data['due_date'] ?? null) ? Carbon::parse($data['due_date'])->toDateString() : $date;

            return [['due_date' => $due, 'invoice_portion' => '100', 'payment_amount' => $payable, 'outstanding' => $payable]];
        }

        $rows = [];
        $left = $payable;
        foreach ($terms->values() as $i => $term) {
            $amount = $i === $terms->count() - 1 ? $left : TaxCalculator::round(bcdiv(bcmul($payable, (string) $term->invoice_portion, 9), '100', 9));
            $left = bcsub($left, $amount, 3);
            $rows[] = ['due_date' => Carbon::parse($date)->addDays((int) $term->credit_days)->toDateString(), 'invoice_portion' => (string) $term->invoice_portion,
                'payment_amount' => $amount, 'outstanding' => $amount];
        }

        return $rows;
    }

    private function rate(Company $company, int $from, int $to, string $date): ?string
    {
        try {
            return app(ExchangeRates::class)->rate($company->id, $from, $to, $date)['rate'];
        } catch (Throwable) {
            return null; // validation asks for it
        }
    }
}
