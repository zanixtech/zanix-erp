<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Accounting\Taxes\TaxCalculator;
use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\Controllers\LandedCostController;
use App\Inventory\DamagedGoods;
use App\Inventory\StockLedger;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\Credits;
use App\Selling\PartyAccounts;
use App\Selling\Visits;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What sales and purchase invoices share (spec §6.3): lines priced from the
 * price list in the invoice currency, taxes from the template, payment terms
 * into a schedule and due date, and, with "Update Stock", the stock movement
 * (the invoice does the skipped delivery's or receipt's job). Amounts are kept
 * exact to 3 decimals; the ledger is posted in the company's currency.
 */
abstract class InvoiceController extends TransactionController
{
    /** The ledger lines and stock moves for the submitted invoice. */
    abstract protected function post(Document $invoice, Company $company): void;

    public function __construct(
        protected readonly DocumentService $documents,
        protected readonly GeneralLedger $ledger,
        protected readonly StockLedger $stock,
    ) {}

    protected function accountField(): ?string
    {
        return $this->kind() === 'sales' ? 'income_account_id' : 'expense_account_id';
    }

    /** An amount paid now with "Paid With" empty: the territory's cash payment method, shown before saving. */
    public function formFills(): array
    {
        return ['paid_now_method_id'];
    }

    public function prepare(array $data): array
    {
        $data = $this->prepareLines($data);
        // The invoice says itself when the rest is paid: the customer's usual terms don't.
        if (filled($data['pay_rest'] ?? null)) {
            $data['payment_terms_template_id'] = null;
        }
        // Paid now goes into the account of the payment method chosen (the territory's, when none was).
        $data['paid_now_account_id'] = filled($data['paid_now_method_id'] ?? null) ? DB::table('payment_methods')->where('id', $data['paid_now_method_id'])->value('account_id') : null;
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        if (! $company) {
            return $data;
        }
        $party = filled($data[$this->partyField()] ?? null) ? DB::table($this->partyType().'s')->find($data[$this->partyField()]) : null;
        $date = Carbon::parse($data['posting_date'] ?? now())->toDateString();

        $data['withholding_amount'] = $this->withholding($company, $party, $data['net_total']);
        $data['outstanding_amount'] = bcsub($data['grand_total'], $data['withholding_amount'], 3);
        $data['status'] = 'Draft';

        $data['payment_schedule'] = $this->schedule($data, $date);
        if ($data['payment_schedule'] && (filled($data['payment_terms_template_id'] ?? null) || blank($data['due_date'] ?? null))) {
            $data['due_date'] = end($data['payment_schedule'])['due_date'];
        }

        return $data;
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        $errors = [];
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
            } elseif ($this->kind() === 'sales' && $warehouse->is_damaged) {
                $errors["items.{$i}.warehouse_id"] = DamagedGoods::notForSale($n, $warehouse);
            } elseif (! isset($errors["items.{$i}.qty"]) && ! $this->isBundle($item->id)) {
                $errors += app(BatchSerial::class)->rowErrors("items.{$i}", $n, $item, $row + [
                    'qty_in_stock_unit' => $row['stock_qty'] ?? '0', 'from_warehouse_id' => $this->kind() === 'sales' ? $warehouse->id : null,
                ], Carbon::parse($data['posting_date'])->toDateString());
            }
        } elseif (($item->is_stock_item || ($this->kind() === 'sales' && $this->isBundle((int) $item->id))) && empty($data['update_stock'])) {
            $errors["items.{$i}.item_id"] = $this->kind() === 'sales'
                ? __('Row :n: :item keeps stock. Tick "Update Stock" so this invoice takes it out of stock.', ['n' => $n, 'item' => $item->item_name])
                : __('Row :n: :item keeps stock. Tick "Update Stock" so this invoice adds it to stock.', ['n' => $n, 'item' => $item->item_name]);
        }

        return $errors;
    }

    public function beforeSubmit(Document $document): void
    {
        parent::beforeSubmit($document);
        $this->kind() === 'sales' && Visits::requireCheckIn((int) $document->company_id, (int) $document->customer_id);
        $company = Company::query()->findOrFail($document->company_id);
        $account = $this->kind() === 'sales' ? ($document->receivable_account_id ?: $company->default_receivable_account_id) : $company->default_payable_account_id;
        if (! $account) {
            throw ValidationException::withMessages(['company_id' => $this->kind() === 'sales'
                ? __('Set the company\'s receivable account (Setup → Company → Selling and Buying) first.')
                : __('Set the company\'s payable account (Setup → Company → Selling and Buying) first.')]);
        }
        if ($document->update_stock && ! $company->default_inventory_account_id) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock account (Setup → Company → Stock) before moving stock, so its value can be posted.')]);
        }
        // Bought goods' cost can change later (a back-dated receipt, a landed cost): the change is posted to stock adjustment.
        if ($this->kind() === 'purchase' && $document->update_stock && ! $company->stock_adjustment_account_id) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock adjustment account (Setup → Company → Stock) before receiving stock on an invoice, so cost differences can be posted.')]);
        }
        // Goods sold need a cost-of-goods account: the line's (the territory's), else the company's.
        if ($this->kind() === 'sales' && $document->update_stock && ! $company->default_cogs_account_id
            && $this->documents->rows($document, 'items')->contains(fn ($row) => blank($row->expense_account_id ?? null))) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s cost of goods sold account (Setup → Company → Stock) before selling from stock, so the cost of what is sold can be posted.')]);
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $this->post($document, $company);
        DB::table($this->kind().'_invoices')->where('id', $document->getKey())->update(['status' => 'Unpaid']);
        $this->afterPosting($document);
        $this->payNow($document);
    }

    /** What else settles part of the invoice at once (before "paid now" takes the rest). */
    protected function afterPosting(Document $invoice): void {}

    /** "Paid now" (spec §6.1): the invoice's Payment, made and submitted in the background, so the accounting stays the same. */
    private function payNow(Document $invoice): void
    {
        if (! $invoice->paid_now_method_id) {
            return;
        }
        $outstanding = (string) DB::table($this->kind().'_invoices')->where('id', $invoice->getKey())->value('outstanding_amount');
        // An instalment sale takes its down payment now; otherwise the whole invoice.
        $amount = filled($invoice->paid_now_amount) ? (string) $invoice->paid_now_amount
            : ($invoice->instalment_count ? (string) ($invoice->down_payment ?? '0') : $outstanding);
        if (bccomp($amount, $outstanding, 3) > 0) {
            throw ValidationException::withMessages(['paid_now_amount' => __('Only :left is owed on this invoice. Lower the amount paid now.', ['left' => $outstanding])]);
        }
        if (bccomp($amount, '0', 3) <= 0) {
            return;
        }
        $sales = $this->kind() === 'sales';
        $payment = $this->documents->create(DocType::named('payment_entry'), [
            'payment_type' => $sales ? 'Receive' : 'Pay', $this->partyField() => $invoice->{$this->partyField()}, 'company_id' => $invoice->company_id,
            'posting_date' => $invoice->posting_date->toDateString(),
            'lines' => [['payment_method_id' => $invoice->paid_now_method_id, 'amount' => $amount, 'exchange_rate' => $invoice->conversion_rate]],
            'references' => [['reference_name' => $invoice->name, 'allocated_amount' => $amount]],
        ]);
        DB::table('payment_entries')->where('id', $payment->getKey())->update(['paid_with_type' => $this->kind().'_invoice', 'paid_with_id' => $invoice->getKey(), 'paid_with' => $invoice->name,
            'pos_shift_id' => $invoice->pos_shift_id ?? null]); // a till's sale counts in its shift
        $this->documents->submit($payment->refresh());
    }

    /** Instalment sales (spec §6.3): the down payment now, then equal monthly payments; the last takes the rounding. */
    private function instalments(array $data, string $date, string $payable): array
    {
        $count = (int) $data['instalment_count'];
        $down = Decimal::is($data['down_payment'] ?? null) ? bcadd((string) $data['down_payment'], '0', 3) : '0.000';
        $decimals = (int) (DB::table('currencies')->where('id', $data['currency_id'] ?? 0)->value('fraction_digits') ?? 0);
        $rest = bcsub($payable, $down, 3);
        $each = bcadd(bcdiv($rest, (string) $count, 9), '0.'.str_repeat('0', $decimals).'5', $decimals);
        $start = filled($data['instalment_start'] ?? null) ? Carbon::parse($data['instalment_start']) : Carbon::parse($date)->addMonthNoOverflow();
        $portion = fn (string $amount) => bccomp($payable, '0', 3) > 0 ? bcdiv(bcmul($amount, '100', 9), $payable, 9) : '0';

        $rows = bccomp($down, '0', 3) > 0 ? [['due_date' => $date, 'invoice_portion' => $portion($down), 'payment_amount' => $down, 'outstanding' => $down]] : [];
        $left = $rest;
        for ($k = 0; $k < $count; $k++) {
            $amount = $k === $count - 1 ? $left : $each;
            $left = bcsub($left, $amount, 3);
            $rows[] = ['due_date' => $start->copy()->addMonthsNoOverflow($k)->toDateString(), 'invoice_portion' => $portion($amount), 'payment_amount' => bcadd($amount, '0', 3), 'outstanding' => bcadd($amount, '0', 3)];
        }

        return $rows;
    }

    /** As many days to pay as the invoice it is copied from. */
    public function copiedTo(string $from, string $to, array $data): array
    {
        $days = (int) Carbon::parse($from)->diffInDays(Carbon::parse($to));
        $move = fn (mixed $date) => filled($date) ? Carbon::parse($date)->addDays($days)->toDateString() : null;
        foreach (['due_date', 'instalment_start'] as $name) {
            if (array_key_exists($name, $data)) {
                $data[$name] = $move($data[$name]);
            }
        }
        foreach ($data['planned_payments'] ?? [] as $i => $payment) {
            $data['planned_payments'][$i]['due_date'] = $move($payment['due_date']);
        }

        return $data;
    }

    /** Payments planned one by one: what isn't planned (paid now, or with points) is due today. */
    private function planned(array $payments, string $date, string $payable): array
    {
        $payments = collect($payments)->filter(fn ($p) => Decimal::is($p['payment_amount'] ?? null) && strtotime((string) ($p['due_date'] ?? '')) !== false)
            ->map(fn ($p) => ['due_date' => Carbon::parse($p['due_date'])->toDateString(), 'amount' => bcadd((string) $p['payment_amount'], '0', 3)])->sortBy('due_date')->values();
        $now = $payments->reduce(fn (string $left, array $p) => bcsub($left, $p['amount'], 3), $payable);

        return $payments->when(bccomp($now, '0', 3) > 0, fn ($all) => $all->prepend(['due_date' => $date, 'amount' => $now]))
            ->map(fn (array $p) => ['due_date' => $p['due_date'], 'invoice_portion' => bccomp($payable, '0', 3) > 0 ? bcdiv(bcmul($p['amount'], '100', 9), $payable, 9) : '0',
                'payment_amount' => $p['amount'], 'outstanding' => $p['amount']])->values()->all();
    }

    /** Payments made by "Paid now" on this invoice. */
    private function paidNowPayments(Document $invoice)
    {
        return Document::for(DocType::named('payment_entry'))->newQuery()
            ->where(['paid_with_type' => $this->kind().'_invoice', 'paid_with_id' => $invoice->getKey(), 'docstatus' => 1])->get();
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        if (filled($data['instalment_count'] ?? null)) {
            if (! ctype_digit((string) $data['instalment_count']) || (int) $data['instalment_count'] < 1 || (int) $data['instalment_count'] > 120) {
                return ['instalment_count' => __('Enter the number of monthly instalments, from 1 to 120.')];
            }
            if (Decimal::is($data['down_payment'] ?? null) && (bccomp((string) $data['down_payment'], '0', 3) < 0 || bccomp((string) $data['down_payment'], (string) $data['outstanding_amount'], 3) >= 0)) {
                return ['down_payment' => __('The down payment must be less than the invoice total, leaving something for the instalments.')];
            }
            if (filled($data['instalment_start'] ?? null) && $data['instalment_start'] < Carbon::parse($data['posting_date'])->toDateString()) {
                return ['instalment_start' => __('The first instalment can\'t be due before the invoice date.')];
            }
        }
        if (blank($data['paid_now_method_id'] ?? null)) {
            return filled($data['paid_now_amount'] ?? null) ? ['paid_now_method_id' => __('Choose how it was paid, or clear the amount paid now.')] : [];
        }
        $method = DB::table('payment_methods')->join('accounts', 'accounts.id', '=', 'payment_methods.account_id')
            ->where('payment_methods.id', $data['paid_now_method_id'])->first(['payment_methods.*', 'accounts.account_currency_id']);
        $company = Company::query()->find($data['company_id']);
        if (! $method || (int) $method->company_id !== (int) $data['company_id'] || ! $method->is_enabled) {
            return ['paid_now_method_id' => __('Choose an enabled payment method of this company.')];
        }
        if ((int) ($method->account_currency_id ?: $company?->default_currency_id) !== (int) ($data['currency_id'] ?? 0)) {
            return ['paid_now_method_id' => __(':method is in another currency than the invoice. Choose a method in the invoice\'s currency, or record a Payment afterwards.', ['method' => $method->method_name])];
        }
        if (filled($data['paid_now_amount'] ?? null) && (! Decimal::is($data['paid_now_amount']) || bccomp((string) $data['paid_now_amount'], '0', 3) <= 0
            || bccomp((string) $data['paid_now_amount'], (string) ($data['grand_total'] ?? '0'), 3) > 0)) {
            return ['paid_now_amount' => __('The amount paid now must be more than 0 and no more than the invoice total. Leave it empty for the whole invoice.')];
        }

        return [];
    }

    public function beforeCancel(Document $document): void
    {
        $payments = DB::table('payment_entry_references')->join('payment_entries', 'payment_entries.id', '=', 'payment_entry_references.parent_id')
            ->where(['payment_entry_references.parent_type' => 'payment_entry', 'payment_entry_references.reference_type' => $this->kind().'_invoice',
                'payment_entry_references.reference_id' => $document->getKey(), 'payment_entries.docstatus' => 1])
            // Its own "paid now" payment doesn't block (it is cancelled with it); careful with NULLs.
            ->where(fn ($q) => $q->whereNull('payment_entries.paid_with_id')->orWhere('payment_entries.paid_with_id', '!=', $document->getKey())
                ->orWhere('payment_entries.paid_with_type', '!=', $this->kind().'_invoice'))
            ->pluck('payment_entries.name')->unique();
        if ($payments->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('Payments are allocated to this invoice (:names). Cancel them first.', ['names' => $payments->join(', ')])]);
        }
        if ($this->kind() === 'purchase' && $document->update_stock) {
            $lines = DB::table('purchase_invoice_items')->where(['parent_type' => 'purchase_invoice', 'parent_id' => $document->getKey()])->pluck('id')->all();
            if (($vouchers = LandedCostController::on('purchase_invoice', $lines))->isNotEmpty()) {
                throw ValidationException::withMessages(['docstatus' => __('Landed costs were added to this invoice\'s goods (:names). Cancel them first.', ['names' => $vouchers->join(', ')])]);
            }
        }
        // A discount given after the sale lowered what it owes: cancelling the invoice under it would leave the discount booked alone.
        $discounts = $this->kind() === 'sales' ? DB::table('invoice_discounts')->where(['sales_invoice_id' => $document->getKey(), 'docstatus' => 1])->pluck('name') : collect();
        if ($discounts->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('Discounts were given on this invoice (:names). Cancel them first.', ['names' => $discounts->join(', ')])]);
        }
        // A submitted return has already taken goods and money back from this invoice: cancelling the invoice under it would count them twice.
        $returns = DB::table($this->kind().'_returns')->where(['return_against_id' => $document->getKey(), 'docstatus' => 1])->pluck('name');
        if ($returns->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('Returns were made against this invoice (:names). Cancel them first.', ['names' => $returns->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        // Its own "paid now" payment goes with it.
        foreach ($this->paidNowPayments($document) as $payment) {
            $this->documents->cancel($payment);
        }
        if ($document->update_stock) {
            $this->stock->cancel($document);
            $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => $this->kind().'_invoice', 'voucher_id' => $document->getKey()]);
            app(BatchSerial::class)->cancel((clone $sles)->pluck('id')->all());
        }
        $this->ledger->reverse($document, auth()->user());
        app(Credits::class)->releaseInvoice($this->kind().'_invoice', (int) $document->getKey());
        DB::table($this->kind().'_invoices')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        $type = $this->kind().'_return';

        return [new DocumentAction('addPayment', __('Add Payment'), 'heroicon-o-banknotes',
            fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && bccomp((string) $d->outstanding_amount, '0', 3) > 0
                && app(Permissions::class)->can($u, DocType::named('payment_entry'), PermissionType::Create),
            fn (Document $d, User $u, array $data) => $this->addPayment($d, $u, $data),
            __('Payment recorded against the invoice; what is still owed is updated.'),
            form: fn (Document $d) => $this->paymentForm($d), primary: true),
            ...($this->kind() === 'sales' ? [new DocumentAction('giveDiscount', __('Give Discount'), 'heroicon-o-tag',
                fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && bccomp((string) $d->outstanding_amount, '0', 3) > 0
                    && bccomp((string) $d->total_taxes, '0', 3) === 0
                    && app(Permissions::class)->can($u, DocType::named('invoice_discount'), PermissionType::Create),
                fn (Document $d, User $u, array $data) => $this->giveDiscount($d, $u, $data),
                __('Discount given: what the customer owes is lower; the invoice stays as it was.'),
                form: fn (Document $d) => $this->discountForm($d))] : []),
            new DocumentAction('makeReturn', __('Make Return'), 'heroicon-o-arrow-uturn-left',
                fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted
                    && DB::table($this->kind().'_invoice_items')->where(['parent_type' => $this->kind().'_invoice', 'parent_id' => $d->getKey()])->whereColumn('returned_qty', '<', 'qty')->exists()
                    && app(Permissions::class)->can($u, DocType::named($type), PermissionType::Create),
                fn (Document $d, User $u) => $this->makeReturn($d, $u),
                __('Return created as a draft with everything that can still be returned. Lower the quantities if only part comes back.')),
            new DocumentAction('useCredit', __('Use advances and credit'), 'heroicon-o-banknotes',
                fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && bccomp((string) $d->outstanding_amount, '0', 3) > 0
                    && app(Permissions::class)->can($u, DocType::named('payment_entry'), PermissionType::Create)
                    && app(Credits::class)->available($this->kind().'_invoice', (object) $d->getAttributes())->isNotEmpty(),
                fn (Document $d, User $u) => app(Credits::class)->apply($d),
                __('The party\'s earlier payments and return credit were taken off this invoice, oldest first. See "Advances and Credit Used".')),
        ];
    }

    /** The questions of "Add Payment": how much (all that is owed to start with), when, and into which cash or bank. */
    private function paymentForm(Document $invoice): array
    {
        $company = Company::query()->find($invoice->company_id);
        $methods = DB::table('payment_methods')->join('accounts', 'accounts.id', '=', 'payment_methods.account_id')
            ->where(['payment_methods.company_id' => $invoice->company_id, 'payment_methods.is_enabled' => true])
            ->orderBy('payment_methods.method_name')
            ->get(['payment_methods.id', 'payment_methods.method_name', 'payment_methods.account_id', 'accounts.account_currency_id'])
            ->filter(fn ($m) => (int) ($m->account_currency_id ?: $company?->default_currency_id) === (int) $invoice->currency_id);
        $accounts = Account::query()->whereIn('id', $methods->pluck('account_id'))->get()->keyBy('id');
        $options = $methods->mapWithKeys(fn ($m) => [$m->id => $m->method_name.' · '.$accounts[$m->account_id]->label()])->all();
        $territory = filled($invoice->territory_id ?? null) ? PartyAccounts::territory((int) $invoice->company_id, (int) $invoice->territory_id) : null;
        $default = $territory?->payment_method_id && isset($options[$territory->payment_method_id]) ? $territory->payment_method_id : (count($options) === 1 ? array_key_first($options) : null);

        return [
            Input::number('amount', __('Amount'))->required()->min(0.001)->default((string) $invoice->outstanding_amount)
                ->help(__('Still owed: :amount. Less leaves the rest owed.', ['amount' => (string) $invoice->outstanding_amount])),
            Input::date('posting_date', __('Date'))->required()->default(now()->toDateString()),
            Input::select('payment_method_id', __('Paid With'), $options)->required()->default($default)
                ->help(__('The cash or bank account it goes into comes with the payment method.')),
            Input::text('reference_no', __('Reference No.')),
            Input::textarea('remarks', __('Remarks'), 2),
        ];
    }

    /** "Add Payment" on a submitted invoice: the Payment against it, made and submitted; the user stays on the invoice. */
    public function addPayment(Document $invoice, User $user, array $data): string
    {
        $left = (string) DB::table($this->kind().'_invoices')->where('id', $invoice->getKey())->value('outstanding_amount');
        $amount = (string) ($data['amount'] ?? '');
        if (! Decimal::is($amount) || bccomp($amount, '0', 3) <= 0 || bccomp($amount, $left, 3) > 0) {
            throw ValidationException::withMessages(['data.amount' => __('The amount must be more than 0 and no more than the :left still owed.', ['left' => $left])]);
        }
        // One step: a Payment that fails to submit leaves no draft behind.
        $payment = DB::transaction(fn () => $this->documents->submit($this->documents->create(DocType::named('payment_entry'), array_filter([
            'payment_type' => $this->kind() === 'sales' ? 'Receive' : 'Pay', $this->partyField() => $invoice->{$this->partyField()}, 'company_id' => $invoice->company_id,
            'posting_date' => $data['posting_date'], 'reference_no' => $data['reference_no'] ?? null, 'remarks' => $data['remarks'] ?? null,
            // At the day's rate (the invoice's when none is on file): a change since the invoice is a real exchange gain or loss.
            'lines' => [['payment_method_id' => $data['payment_method_id'], 'amount' => $amount]],
            'references' => [['reference_name' => $invoice->name, 'allocated_amount' => $amount]],
        ], fn ($v) => filled($v)), $user)->refresh(), $user));

        return DocumentUrls::edit('payment_entry', $payment->getKey());
    }

    /** The questions of "Give Discount", as on NLD: how much, when, which discount account and cost center, and why. */
    private function discountForm(Document $invoice): array
    {
        $accounts = Account::query()->where(['company_id' => $invoice->company_id, 'is_group' => false])->whereIn('root_type', ['Income', 'Expense'])
            ->orderBy('account_number')->get()->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all();
        $territory = filled($invoice->territory_id ?? null) ? PartyAccounts::territory((int) $invoice->company_id, (int) $invoice->territory_id) : null;
        $centers = DB::table('cost_centers')->where(['company_id' => $invoice->company_id, 'is_group' => false])->orderBy('cost_center_name')->pluck('cost_center_name', 'id')->all();

        return [
            Input::number('amount', __('Discount Amount'))->required()->min(0.001)
                ->help(__('Still owed: :amount. The customer will owe that less the discount.', ['amount' => (string) $invoice->outstanding_amount])),
            Input::date('posting_date', __('Date'))->required()->default(now()->toDateString()),
            Input::select('discount_account_id', __('Discount Account'), $accounts)->required()->searchable()
                ->default($territory?->discount_account_id ?? $invoice->discount_account_id),
            Input::select('cost_center_id', __('Cost Center'), $centers)->default($invoice->cost_center_id ?: Company::query()->find($invoice->company_id)?->default_cost_center_id),
            Input::textarea('remarks', __('Reason / Remark'), 2)->default(__('Collection discount on :name', ['name' => $invoice->name])),
        ];
    }

    /** "Give Discount": the Invoice Discount made and submitted in one step; the user stays on the invoice. */
    public function giveDiscount(Document $invoice, User $user, array $data): string
    {
        try {
            $discount = DB::transaction(fn () => $this->documents->submit($this->documents->create(DocType::named('invoice_discount'), array_filter([
                'sales_invoice_id' => $invoice->getKey(), 'amount' => $data['amount'] ?? null, 'posting_date' => $data['posting_date'] ?? null,
                'discount_account_id' => $data['discount_account_id'] ?? null, 'cost_center_id' => $data['cost_center_id'] ?? null, 'remarks' => $data['remarks'] ?? null,
            ], fn ($v) => filled($v)), $user)->refresh(), $user));
        } catch (ValidationException $e) {
            // Its own questions' messages go under them in the dialog.
            $asked = ['amount', 'posting_date', 'discount_account_id', 'cost_center_id', 'remarks'];
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $key) => [(in_array($key, $asked, true) ? 'data.' : '').$key => $m])->all());
        }

        return DocumentUrls::edit('invoice_discount', $discount->getKey());
    }

    /** A draft return of what is left on the invoice. */
    public function makeReturn(Document $invoice, User $user): Document
    {
        // Goods that went through a delivery note or receipt go back through stock too.
        $rows = DB::table($this->kind().'_invoice_items')->where(['parent_type' => $this->kind().'_invoice', 'parent_id' => $invoice->getKey()])
            ->whereColumn('returned_qty', '<', 'qty')->orderBy('idx')->get();

        return $this->documents->create(DocType::named($this->kind().'_return'), [
            $this->partyField() => $invoice->{$this->partyField()}, 'company_id' => $invoice->company_id, 'return_against_id' => $invoice->getKey(),
            'posting_date' => now()->toDateString(), 'update_stock' => (bool) $invoice->update_stock || $rows->contains(fn ($r) => ($r->dn_detail_id ?? null) || ($r->pr_detail_id ?? null)),
            'items' => $rows->map(fn ($r) => array_filter([
                'invoice_detail_id' => $r->id, 'item_id' => $r->item_id, 'qty' => bcsub((string) $r->qty, (string) $r->returned_qty, 6),
                // Goods that left on a delivery note (or came on a receipt) go back to its warehouse.
                'warehouse_id' => $r->warehouse_id ?? $this->chainWarehouse($r), 'batch_id' => $r->batch_id, 'serial_nos' => $r->serial_nos,
            ], fn ($v) => $v !== null))->all(),
        ], $user);
    }

    private function chainWarehouse(object $line): ?int
    {
        $id = ($line->dn_detail_id ?? null) ? DB::table('delivery_note_items')->where('id', $line->dn_detail_id)->value('warehouse_id')
            : (($line->pr_detail_id ?? null) ? DB::table('purchase_receipt_items')->where('id', $line->pr_detail_id)->value('warehouse_id') : null);

        return $id ? (int) $id : null;
    }

    protected function movesStock(object $item, array|Document $invoice): bool
    {
        $update = is_array($invoice) ? ! empty($invoice['update_stock']) : (bool) $invoice->update_stock;

        return $update && ($item->is_stock_item || $this->isBundle((int) $item->id));
    }

    protected function isBundle(int $itemId): bool
    {
        return Bundles::is($itemId);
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
        if (! empty($data['planned_payments'])) {
            return $this->planned($data['planned_payments'], $date, $payable);
        }
        if ((int) ($data['instalment_count'] ?? 0) > 0) {
            return $this->instalments($data, $date, $payable);
        }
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
}
