<?php

namespace App\Selling\Controllers;

use App\Accounting\ExchangeRates;
use App\Accounting\GeneralLedger;
use App\Accounting\Taxes\TaxCalculator;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The Payment document (spec §6.1, ERPNext's Payment Entry): money received
 * from a customer or paid to a supplier, in one or more methods and
 * currencies, settling one or several invoices fully or in part; what is left
 * is an advance on the party's account. An invoice in another currency is
 * cleared at the rate it was booked at, and the difference with today's
 * value goes to exchange gain or loss.
 */
class PaymentEntryController extends DocumentController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly GeneralLedger $ledger,
    ) {}

    public function prepare(array $data): array
    {
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        if (! $company) {
            return $data;
        }
        $receive = ($data['payment_type'] ?? 'Receive') === 'Receive';
        $receive ? $data['supplier_id'] = null : $data['customer_id'] = null;
        if (! $receive) {
            $data['withholding_amount'] = '0.000';
        }
        $date = Carbon::parse($data['posting_date'] ?? now())->toDateString();

        // A customer's payment that doesn't say how goes to their territory's cash payment method (spec §6.3).
        $territoryCash = $receive && filled($data['customer_id'] ?? null)
            ? PartyAccounts::territory($company->id, (int) DB::table('customers')->where('id', $data['customer_id'])->value('territory_id') ?: null)?->payment_method_id : null;
        $paid = $fees = '0';
        $lineRates = []; // currency => the rate its money came in at
        foreach ($data['lines'] ?? [] as $i => $line) {
            if ($territoryCash && blank($line['payment_method_id'] ?? null)) {
                $line['payment_method_id'] = $territoryCash;
            }
            $account = DB::table('payment_methods')->join('accounts', 'accounts.id', '=', 'payment_methods.account_id')
                ->where('payment_methods.id', $line['payment_method_id'] ?? 0)->first(['accounts.account_currency_id']);
            $currency = $account?->account_currency_id ?: $company->default_currency_id;
            $line['currency_id'] = $currency;
            $line['cheque_no'] = filled($line['cheque_no'] ?? null) ? trim((string) $line['cheque_no']) : null;
            if ($line['cheque_no'] && blank($line['cheque_date'] ?? null)) {
                $line['cheque_date'] = $date;
            }
            if ((int) $currency === (int) $company->default_currency_id) {
                $line['exchange_rate'] = '1';
            } elseif (blank($line['exchange_rate'] ?? null)) {
                // No rate on file for the day: the rate of an invoice it pays in that currency.
                $line['exchange_rate'] = $this->rate($company, (int) $currency, $date) ?? $this->invoiceRate($data, $receive, (int) $company->id, (int) $currency);
            }
            if (is_numeric($line['exchange_rate'] ?? null)) {
                $lineRates[(int) $currency] ??= (string) $line['exchange_rate'];
            }
            $line['base_amount'] = is_numeric($line['amount'] ?? null) && is_numeric($line['exchange_rate'] ?? null)
                ? TaxCalculator::round(bcmul((string) $line['amount'], (string) $line['exchange_rate'], 9)) : '0.000';
            $paid = bcadd($paid, $line['base_amount'], 3);
            $hasFee = is_numeric($line['fee'] ?? null) && bccomp((string) $line['fee'], '0', 3) !== 0;
            $line['base_fee'] = $hasFee && is_numeric($line['exchange_rate'] ?? null) ? TaxCalculator::round(bcmul((string) $line['fee'], (string) $line['exchange_rate'], 9)) : null;
            $fees = bcadd($fees, $line['base_fee'] ?? '0', 3);
            $data['lines'][$i] = $line;
        }
        $withheld = is_numeric($data['withholding_amount'] ?? null) ? bcadd((string) $data['withholding_amount'], '0', 3) : '0.000';
        $data['total_paid'] = $paid;
        $data['total_fees'] = $fees;

        // Settle invoices: each one's allocation, cleared at its own rate; today's value counts against the money.
        $available = bcadd($paid, $withheld, 3);
        $applied = $cleared = '0';
        foreach ($data['references'] ?? [] as $i => $ref) {
            $invoice = $this->invoice($receive, $ref['reference_name'] ?? '', (int) $company->id);
            if (! $invoice) {
                continue;
            }
            // Money in the invoice's own currency clears it at the rate that money came in at; otherwise at the day's rate.
            $nowRate = (int) $invoice->currency_id === (int) $company->default_currency_id ? '1'
                : ($lineRates[(int) $invoice->currency_id] ?? $this->rate($company, (int) $invoice->currency_id, $date) ?? (string) $invoice->conversion_rate);
            $ref['reference_type'] = $receive ? 'sales_invoice' : 'purchase_invoice';
            $ref['reference_id'] = $invoice->id;
            $ref['outstanding'] = (string) $invoice->outstanding_amount;
            $ref['invoice_rate'] = (string) $invoice->conversion_rate;
            if (blank($ref['allocated_amount'] ?? null)) {
                $left = bcsub($available, $applied, 3);
                $inInvoiceCurrency = bcdiv($left, $nowRate, 3);
                $ref['allocated_amount'] = bccomp($inInvoiceCurrency, (string) $invoice->outstanding_amount, 3) < 0 ? $inInvoiceCurrency : (string) $invoice->outstanding_amount;
                if (bccomp($ref['allocated_amount'], '0', 3) <= 0) {
                    $ref['allocated_amount'] = '0.000';
                }
            }
            if (! is_numeric($ref['allocated_amount'])) {
                // "1,000" or "1٬000": left for the field check, which says it must be a number.
                $data['references'][$i] = $ref;

                continue;
            }
            $allocated = (string) $ref['allocated_amount'];
            $ref['base_allocated'] = TaxCalculator::round(bcmul($allocated, (string) $invoice->conversion_rate, 9));
            $applied = bcadd($applied, TaxCalculator::round(bcmul($allocated, $nowRate, 9)), 3);
            $cleared = bcadd($cleared, $ref['base_allocated'], 3);
            $data['references'][$i] = $ref;
        }
        $data['total_allocated'] = $applied;
        $data['exchange_difference'] = bcsub($applied, $cleared, 3);
        $data['unallocated_amount'] = bcsub($available, $applied, 3);

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $company = Company::query()->findOrFail($data['company_id']);
        $receive = $data['payment_type'] === 'Receive';
        $partyField = $receive ? 'customer_id' : 'supplier_id';
        $party = DB::table($receive ? 'customers' : 'suppliers')->find($data[$partyField] ?? null);
        $errors = [];

        if (! $party || ! $party->is_enabled) {
            $errors[$partyField] = $receive ? __('Choose the customer who is paying.') : __('Choose the supplier being paid.');
        }
        foreach ($data['lines'] ?? [] as $i => $line) {
            $method = DB::table('payment_methods')->find($line['payment_method_id'] ?? null);
            if (! $method || (int) $method->company_id !== $company->id || ! $method->is_enabled) {
                $errors["lines.{$i}.payment_method_id"] = __('Row :n: choose an enabled payment method of this company.', ['n' => $i + 1]);
            }
            if (! is_numeric($line['amount'] ?? null) || bccomp((string) $line['amount'], '0', 3) <= 0) {
                $errors["lines.{$i}.amount"] = __('Row :n: the amount must be more than 0.', ['n' => $i + 1]);
            }
            if (is_numeric($line['fee'] ?? null) && bccomp((string) $line['fee'], '0', 3) < 0) {
                $errors["lines.{$i}.fee"] = __('Row :n: the fee can\'t be negative.', ['n' => $i + 1]);
            } elseif (is_numeric($line['fee'] ?? null) && bccomp((string) $line['fee'], '0', 3) > 0 && $method && ! $method->fee_account_id) {
                $errors["lines.{$i}.fee"] = __('Row :n: :method has no fee account. Set one on the payment method (Accounting → Payment Method), for example Bank Charges.', ['n' => $i + 1, 'method' => $method->method_name]);
            }
            if (filled($line['cheque_no'] ?? null) && (int) ($line['currency_id'] ?? 0) !== (int) $company->default_currency_id) {
                $errors["lines.{$i}.cheque_no"] = __('Row :n: cheques are kept in the company\'s currency. Choose a payment method in that currency, or leave the cheque number empty.', ['n' => $i + 1]);
            }
            if (! is_numeric($line['exchange_rate'] ?? null) || bccomp((string) $line['exchange_rate'], '0', 9) <= 0) {
                $errors["lines.{$i}.exchange_rate"] = __('Row :n: there is no exchange rate for this currency today. Enter it here or under Accounting → Currency Exchange.', ['n' => $i + 1]);
            }
        }

        $seen = [];
        foreach ($data['references'] ?? [] as $i => $ref) {
            $n = $i + 1;
            $invoice = $this->invoice($receive, $ref['reference_name'] ?? '', $company->id);
            if (! $invoice || (int) $invoice->{$partyField} !== (int) ($data[$partyField] ?? 0)) {
                $errors["references.{$i}.reference_name"] = __('Row :n: :name isn\'t a submitted invoice of this :party.', ['n' => $n, 'name' => $ref['reference_name'] ?? '', 'party' => $receive ? __('customer') : __('supplier')]);

                continue;
            }
            if (isset($seen[$invoice->id])) {
                $errors["references.{$i}.reference_name"] = __('Row :n: :name is already in row :first.', ['n' => $n, 'name' => $invoice->name, 'first' => $seen[$invoice->id]]);
            }
            $seen[$invoice->id] = $n;
            // The payment comes off the customer's receivable account; the invoice must be in the same one.
            if ($receive && ! empty($invoice->receivable_account_id) && $party && (int) $invoice->receivable_account_id !== PartyAccounts::receivable($company, (int) $party->id)) {
                $errors["references.{$i}.reference_name"] = __('Row :n: :name is owed in account :account, but the customer\'s receivable account is now another one. Pay it with a journal entry, or set the customer\'s account back.', [
                    'n' => $n, 'name' => $invoice->name, 'account' => DB::table('accounts')->where('id', $invoice->receivable_account_id)->value('account_name')]);
            }
            $allocated = (string) ($ref['allocated_amount'] ?? '0');
            if (! is_numeric($ref['allocated_amount'] ?? null) || bccomp($allocated, '0', 3) <= 0) {
                $errors["references.{$i}.allocated_amount"] = __('Row :n: nothing is left of the payment for this invoice. Remove the row or pay more.', ['n' => $n]);
            } elseif (bccomp($allocated, (string) $invoice->outstanding_amount, 3) > 0) {
                $errors["references.{$i}.allocated_amount"] = __('Row :n: only :left is outstanding on :name.', ['n' => $n, 'left' => (string) $invoice->outstanding_amount, 'name' => $invoice->name]);
            }
        }

        if (! $errors && bccomp((string) $data['unallocated_amount'], '0', 3) < 0) {
            $errors['references'] = __('The invoices take :more more than the payment (in company currency). Lower the allocations or add money.', ['more' => ltrim((string) $data['unallocated_amount'], '-')]);
        }
        if ($receive && bccomp((string) ($data['withholding_amount'] ?? '0'), '0', 3) > 0 && ! ($party?->tax_withholding_category_id)) {
            $errors['withholding_amount'] = __('This customer has no tax withholding category. Set one on the customer to record tax they withheld.');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        foreach (['default_receivable_account_id' => __('receivable'), 'default_payable_account_id' => __('payable')] as $field => $label) {
            if (! $company->{$field}) {
                throw ValidationException::withMessages(['company_id' => __('Set the company\'s :account account (Setup → Company → Selling and Buying) first.', ['account' => $label])]);
            }
        }
        $cheques = $this->documents->rows($document, 'lines')->filter(fn ($l) => filled($l->cheque_no));
        $chequeAccount = $document->payment_type === 'Receive' ? 'cheques_received_account_id' : 'cheques_issued_account_id';
        if ($cheques->isNotEmpty() && ! $company->{$chequeAccount}) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s cheques :kind account (Setup → Company → Selling and Buying) first.', ['kind' => $document->payment_type === 'Receive' ? __('received') : __('issued')])]);
        }
        if (bccomp((string) $document->exchange_difference, '0', 3) !== 0 && (! $company->exchange_gain_account_id || ! $company->exchange_loss_account_id)) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s exchange gain and loss accounts (Setup → Company → Selling and Buying) first.')]);
        }
        // Someone may have paid these invoices meanwhile: check again under a lock.
        foreach ($this->documents->rows($document, 'references') as $ref) {
            $outstanding = DB::table($ref->reference_type.'s')->where('id', $ref->reference_id)->lockForUpdate()->value('outstanding_amount');
            if (bccomp((string) $ref->allocated_amount, (string) $outstanding, 3) > 0) {
                throw ValidationException::withMessages(['references' => __(':name has only :left outstanding now; it may have been paid meanwhile. Save again to refresh.', ['name' => $ref->reference_name, 'left' => (string) $outstanding])]);
            }
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $receive = $document->payment_type === 'Receive';
        $party = $receive ? ['party_type' => 'customer', 'party_id' => (int) $document->customer_id] : ['party_type' => 'supplier', 'party_id' => (int) $document->supplier_id];
        $lines = [];

        foreach ($this->documents->rows($document, 'lines') as $line) {
            // A cheque waits in the cheques account until it clears into the method's account.
            $account = filled($line->cheque_no)
                ? ($receive ? $company->cheques_received_account_id : $company->cheques_issued_account_id)
                : DB::table('payment_methods')->where('id', $line->payment_method_id)->value('account_id');
            $base = (string) $line->base_amount;
            $lines[] = ['account_id' => (int) $account, 'debit' => $receive ? $base : '0', 'credit' => $receive ? '0' : $base,
                'debit_in_account_currency' => $receive ? (string) $line->amount : '0', 'credit_in_account_currency' => $receive ? '0' : (string) $line->amount,
                'exchange_rate' => (string) $line->exchange_rate, 'cost_center_id' => $company->default_cost_center_id];
            // The exchange office's or bank's fee: out of the method's account, into its fee account.
            if (bccomp((string) ($line->base_fee ?? '0'), '0', 3) > 0) {
                $method = DB::table('payment_methods')->find($line->payment_method_id);
                $lines[] = ['account_id' => (int) $method->fee_account_id, 'debit' => (string) $line->base_fee, 'credit' => '0', 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Transfer fee')];
                $lines[] = ['account_id' => (int) $method->account_id, 'debit' => '0', 'credit' => (string) $line->base_fee, 'debit_in_account_currency' => '0',
                    'credit_in_account_currency' => (string) $line->fee, 'exchange_rate' => (string) $line->exchange_rate, 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Transfer fee')];
            }
        }
        if (bccomp((string) $document->withholding_amount, '0', 3) > 0) {
            $account = DB::table('customers')->join('tax_withholding_categories', 'tax_withholding_categories.id', '=', 'customers.tax_withholding_category_id')
                ->where('customers.id', $document->customer_id)->value('tax_withholding_categories.account_id');
            $lines[] = ['account_id' => (int) $account, 'debit' => (string) $document->withholding_amount, 'credit' => '0', 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Tax withheld by the customer')];
        }

        $cleared = $this->documents->rows($document, 'references')->reduce(fn (string $s, $r) => bcadd($s, (string) $r->base_allocated, 3), '0');
        $partyAmount = bcadd($cleared, (string) $document->unallocated_amount, 3);
        // A customer's money comes off their own receivable account (spec §6.3), as their invoices were posted to it.
        $lines[] = ['account_id' => (int) ($receive ? PartyAccounts::receivable($company, (int) $document->customer_id) : $company->default_payable_account_id),
            'debit' => $receive ? '0' : $partyAmount, 'credit' => $receive ? $partyAmount : '0', 'cost_center_id' => $company->default_cost_center_id] + $party;

        // Receive: more company money than booked is a gain. Pay: paying more than booked is a loss.
        $difference = (string) $document->exchange_difference;
        if (bccomp($difference, '0', 3) !== 0) {
            $gain = $receive ? bccomp($difference, '0', 3) > 0 : bccomp($difference, '0', 3) < 0;
            $amount = ltrim($difference, '-');
            $lines[] = ['account_id' => (int) ($gain ? $company->exchange_gain_account_id : $company->exchange_loss_account_id),
                'debit' => $gain ? '0' : $amount, 'credit' => $gain ? $amount : '0', 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Exchange difference')];
        }

        $this->ledger->post($document, $company->id, $document->posting_date->toDateString(), $lines, auth()->user());
        $this->settle($document, 1);
        ChequeController::createFor($document);
    }

    public function onCancel(Document $document): void
    {
        $this->ledger->reverse($document, auth()->user());
        $this->settle($document, -1);
        app(Credits::class)->releaseSource('payment_entry', (int) $document->getKey());
        app(ChequeController::class)->cancelFor($document);
    }

    /** Lowers (or, cancelled, restores) what the invoices still owe, their schedules and status. */
    private function settle(Document $payment, int $sign): void
    {
        foreach ($this->documents->rows($payment, 'references') as $ref) {
            $table = $ref->reference_type.'s';
            $invoice = DB::table($table)->where('id', $ref->reference_id)->lockForUpdate()->first();
            $outstanding = bcsub((string) $invoice->outstanding_amount, bcmul((string) $ref->allocated_amount, (string) $sign, 3), 3);
            $full = bcsub((string) $invoice->grand_total, (string) $invoice->withholding_amount, 3);
            DB::table($table)->where('id', $invoice->id)->update(['outstanding_amount' => $outstanding, 'status' => match (true) {
                bccomp($outstanding, '0', 3) <= 0 => 'Paid',
                bccomp($outstanding, $full, 3) < 0 => 'Partly Paid',
                default => 'Unpaid',
            }]);
            self::refreshSchedule($ref->reference_type, (int) $invoice->id, $outstanding);
        }
    }

    /** What is still owed sits on the latest due dates; earlier parts are paid first. */
    public static function refreshSchedule(string $invoiceType, int $invoiceId, string $outstanding): void
    {
        $left = $outstanding;
        foreach (DB::table('payment_schedules')->where(['parent_type' => $invoiceType, 'parent_id' => $invoiceId])->orderByDesc('due_date')->orderByDesc('idx')->get() as $row) {
            $share = bccomp($left, (string) $row->payment_amount, 3) >= 0 ? (string) $row->payment_amount : (bccomp($left, '0', 3) > 0 ? $left : '0');
            DB::table('payment_schedules')->where('id', $row->id)->update(['outstanding' => $share]);
            $left = bcsub($left, $share, 3);
        }
    }

    public function actions(): array
    {
        return [new DocumentAction(
            name: 'getOutstanding',
            label: __('Get outstanding invoices'),
            icon: 'heroicon-o-document-magnifying-glass',
            visible: fn (Document $d, User $user) => $d->docstatus === DocStatus::Draft && ($d->customer_id || $d->supplier_id)
                && app(Permissions::class)->can($user, DocType::named('payment_entry'), PermissionType::Write),
            handler: fn (Document $d, User $user) => $this->fetchOutstanding($d, $user),
            success: __('The unpaid invoices were added, oldest due first, and the payment allocated to them.'),
        )];
    }

    /** Adds the party's unpaid invoices (oldest due first) and lets prepare() allocate the money to them. */
    public function fetchOutstanding(Document $payment, User $user): Document
    {
        $receive = $payment->payment_type === 'Receive';
        $have = $this->documents->rows($payment, 'references')->pluck('reference_name')->all();
        $rows = $this->documents->rows($payment, 'references')->map(fn ($r) => ['id' => $r->getKey(), 'reference_name' => $r->reference_name, 'allocated_amount' => $r->allocated_amount])->all();

        $invoices = DB::table($receive ? 'sales_invoices' : 'purchase_invoices')
            ->where(['company_id' => $payment->company_id, $receive ? 'customer_id' : 'supplier_id' => $receive ? $payment->customer_id : $payment->supplier_id, 'docstatus' => 1])
            ->where('outstanding_amount', '>', 0)->orderBy('due_date')->orderBy('id')->pluck('name');
        foreach ($invoices as $name) {
            if (! in_array($name, $have, true)) {
                $rows[] = ['reference_name' => $name];
            }
        }

        return $this->documents->update($payment, ['references' => $rows], $user);
    }

    private function invoice(bool $receive, string $name, int $companyId): ?object
    {
        return DB::table($receive ? 'sales_invoices' : 'purchase_invoices')->where(['name' => trim($name), 'company_id' => $companyId, 'docstatus' => 1])->first();
    }

    private function invoiceRate(array $data, bool $receive, int $companyId, int $currency): ?string
    {
        foreach ($data['references'] ?? [] as $ref) {
            $invoice = $this->invoice($receive, $ref['reference_name'] ?? '', $companyId);
            if ($invoice && (int) $invoice->currency_id === $currency) {
                return (string) $invoice->conversion_rate;
            }
        }

        return null;
    }

    private function rate(Company $company, int $currency, string $date): ?string
    {
        try {
            return app(ExchangeRates::class)->rate($company->id, $currency, $company->default_currency_id, $date)['rate'];
        } catch (Throwable) {
            return null;
        }
    }
}
