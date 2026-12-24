<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Selling\PartyAccounts;
use App\Selling\Territories;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer Balance Transfer (Hunar, 2026-12-24): moves each customer's balance
 * from one receivable account to another, taken from the books (invoices,
 * payments, returns, credit and opening entries alike), with the customer on
 * both lines so statements and aging stay right. Their invoices and returns
 * kept in the old account are kept in the new one from then on, so payments,
 * returns and discounts on them post there. Cancelling reverses the ledger
 * and puts the documents back, while nothing has been posted on them since.
 */
class CustomerBalanceTransferController extends DocumentController
{
    public function __construct(
        private readonly GeneralLedger $ledger,
        private readonly DocumentService $documents,
    ) {}

    public function prepare(array $data): array
    {
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        $from = filled($data['from_account_id'] ?? null) ? (int) $data['from_account_id'] : null;
        unset($data['documents']); // filled in on submit only
        if (! $company || ! $from) {
            return $data;
        }
        $date = (string) ($data['posting_date'] ?? now()->toDateString());
        $to = filled($data['to_account_id'] ?? null) ? (int) $data['to_account_id'] : null;

        $rows = array_values(array_filter($data['customers'] ?? [], fn ($r) => filled($r['customer_id'] ?? null)));
        if (! $rows && $to) {
            $rows = $this->candidates($company, $from, $to, $date, $data)->map(fn ($id) => ['customer_id' => $id])->all();
        }

        $balances = self::balances($company->id, $from, $date, array_map(fn ($r) => (int) $r['customer_id'], $rows));
        $total = '0';
        foreach ($rows as $i => $row) {
            [$amount, $inAccount] = $balances[(int) $row['customer_id']] ?? ['0.000', '0.000'];
            $rows[$i]['amount'] = $amount;
            $rows[$i]['amount_in_account_currency'] = $inAccount;
            $total = bcadd($total, $amount, 3);
        }
        $data['customers'] = $rows;
        $data['total_amount'] = $total;

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $company = Company::query()->find($data['company_id'] ?? null);
        $from = Account::query()->find($data['from_account_id'] ?? null);
        $to = Account::query()->find($data['to_account_id'] ?? null);
        $errors = [];

        foreach (['from_account_id' => $from, 'to_account_id' => $to] as $field => $account) {
            if (! $account || ! $company || (int) $account->company_id !== $company->id || $account->is_group || $account->root_type !== 'Asset') {
                $errors[$field] = __('Choose a receivable account of this company: an asset account that isn\'t a group, e.g. its Debtors account.');
            }
        }
        if (! $errors && $from->id === $to->id) {
            $errors['to_account_id'] = __('The To account is the same as the From account. Choose the account the balances should go to.');
        }
        if (! $errors && ($from->account_currency_id ?? $company->default_currency_id) !== ($to->account_currency_id ?? $company->default_currency_id)) {
            $errors['to_account_id'] = __('The two accounts are in different currencies. Move balances only between accounts in the same currency.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $rows = array_values($data['customers'] ?? []);
        if (! $rows) {
            throw ValidationException::withMessages(['customers' => __('No customer has a balance in :from and :to as their receivable account. Move the customers first: set their territory to one whose receivable account is :to (or set it on the customer), then save again.', [
                'from' => $from->label(), 'to' => $to->label()])]);
        }

        $names = DB::table('customers')->whereIn('id', array_column($rows, 'customer_id'))->pluck('customer_name', 'id');
        $later = DB::table('gl_entries')->where(['company_id' => $company->id, 'account_id' => $from->id, 'party_type' => 'customer', 'is_cancelled' => false])
            ->whereIn('party_id', array_column($rows, 'customer_id'))->where('posting_date', '>', $data['posting_date'])
            ->groupBy('party_id')->selectRaw('party_id, min(posting_date) as first')->pluck('first', 'party_id');
        $seen = [];
        foreach ($rows as $i => $row) {
            $n = $i + 1;
            $id = (int) $row['customer_id'];
            $name = $names[$id] ?? (string) $id;
            if (isset($seen[$id])) {
                $errors["customers.{$i}.customer_id"] = __('Row :n: :customer is already in row :first.', ['n' => $n, 'customer' => $name, 'first' => $seen[$id]]);

                continue;
            }
            $seen[$id] = $n;
            if (bccomp((string) ($row['amount'] ?? '0'), '0', 3) === 0) {
                $errors["customers.{$i}.customer_id"] = __('Row :n: :customer has no balance in :from on :date. Remove the row.', ['n' => $n, 'customer' => $name, 'from' => $from->label(), 'date' => $data['posting_date']]);
            } elseif (PartyAccounts::receivable($company, $id) !== $to->id) {
                $errors["customers.{$i}.customer_id"] = __('Row :n: :customer\'s receivable account isn\'t :to, so their payments would still go elsewhere. Set their territory to one whose receivable account is :to (or set it on the customer), then save again.', [
                    'n' => $n, 'customer' => $name, 'to' => $to->label()]);
            } elseif (isset($later[$id])) {
                $errors["customers.{$i}.customer_id"] = __('Row :n: :customer has entries in :from after the transfer date (the first on :date). Date the transfer on or after :date.', [
                    'n' => $n, 'customer' => $name, 'from' => $from->label(), 'date' => $later[$id]]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        // Something may have been posted since it was saved: the amounts must still be the balances.
        $rows = $this->documents->rows($document, 'customers');
        DB::table('customers')->whereIn('id', $rows->pluck('customer_id'))->orderBy('id')->lockForUpdate()->pluck('id');
        $balances = self::balances((int) $document->company_id, (int) $document->from_account_id, $document->posting_date->toDateString(), $rows->pluck('customer_id')->map(fn ($v) => (int) $v)->all());
        foreach ($rows as $row) {
            $now = $balances[(int) $row->customer_id][0] ?? '0.000';
            if (bccomp($now, (string) $row->amount, 3) !== 0) {
                throw ValidationException::withMessages(['customers' => __(':customer\'s balance is now :now, not :saved; something was posted meanwhile. Save the transfer again to update it, then submit.', [
                    'customer' => DB::table('customers')->where('id', $row->customer_id)->value('customer_name'), 'now' => $now, 'saved' => (string) $row->amount])]);
            }
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $from = (int) $document->from_account_id;
        $to = (int) $document->to_account_id;
        $rows = $this->documents->rows($document, 'customers');

        $lines = [];
        foreach ($rows as $row) {
            $amount = (string) $row->amount;
            $inAccount = (string) $row->amount_in_account_currency;
            $owes = bccomp($amount, '0', 3) > 0;
            $abs = ltrim($amount, '-');
            $absInAccount = ltrim($inAccount, '-');
            $party = ['party_type' => 'customer', 'party_id' => (int) $row->customer_id, 'cost_center_id' => $company->default_cost_center_id, 'voucher_detail_id' => $row->getKey(),
                'remarks' => $document->remarks];
            // What the customer owes leaves the old account and arrives in the new one (credit they have goes the other way).
            $lines[] = ['account_id' => $to, 'debit' => $owes ? $abs : '0', 'credit' => $owes ? '0' : $abs,
                'debit_in_account_currency' => $owes ? $absInAccount : '0', 'credit_in_account_currency' => $owes ? '0' : $absInAccount] + $party;
            $lines[] = ['account_id' => $from, 'debit' => $owes ? '0' : $abs, 'credit' => $owes ? $abs : '0',
                'debit_in_account_currency' => $owes ? '0' : $absInAccount, 'credit_in_account_currency' => $owes ? $absInAccount : '0'] + $party;
        }
        $this->ledger->post($document, $company->id, $document->posting_date->toDateString(), $lines, auth()->user());

        // Their invoices and returns are kept in the new account from now on.
        $idx = 0;
        $now = now();
        $isDefault = (int) $company->default_receivable_account_id === $from;
        foreach (['sales_invoice', 'sales_return'] as $type) {
            $moved = DB::table($type.'s')->where(['company_id' => $company->id, 'docstatus' => 1])->whereIn('customer_id', $rows->pluck('customer_id'))
                ->where(fn ($q) => $q->where('receivable_account_id', $from)->when($isDefault, fn ($q) => $q->orWhereNull('receivable_account_id')))
                ->orderBy('posting_date')->orderBy('id')->get(['id', 'name', 'customer_id', ...($type === 'sales_invoice' ? ['outstanding_amount'] : [])]);
            foreach ($moved as $doc) {
                DB::table('customer_balance_transfer_documents')->insert([
                    'parent_type' => 'customer_balance_transfer', 'parent_id' => $document->getKey(), 'parent_field' => 'documents', 'idx' => ++$idx,
                    'document_type' => $type, 'document_id' => $doc->id, 'document_name' => $doc->name, 'customer_id' => $doc->customer_id,
                    'outstanding' => $doc->outstanding_amount ?? null, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table($type.'s')->whereIn('id', $moved->pluck('id'))->update(['receivable_account_id' => $to]);
        }
    }

    public function beforeCancel(Document $document): void
    {
        // Payments, invoices or returns posted for these customers since would be split between the two accounts.
        $mine = DB::table('gl_entries')->where(['voucher_type' => 'customer_balance_transfer', 'voucher_id' => $document->getKey(), 'is_cancelled' => false]);
        $last = (int) (clone $mine)->max('id');
        $since = DB::table('gl_entries')->where(['company_id' => $document->company_id, 'party_type' => 'customer', 'is_cancelled' => false])
            ->whereIn('account_id', [(int) $document->from_account_id, (int) $document->to_account_id])
            ->whereIn('party_id', (clone $mine)->pluck('party_id'))->where('id', '>', $last)
            ->distinct()->orderBy('voucher_no')->limit(10)->pluck('voucher_no');
        if ($since->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('These customers have documents posted since the transfer (:names). Cancel them first, or make a new transfer back.', ['names' => $since->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        $this->ledger->reverse($document, auth()->user());
        foreach (DB::table('customer_balance_transfer_documents')->where(['parent_type' => 'customer_balance_transfer', 'parent_id' => $document->getKey()])->get() as $doc) {
            DB::table($doc->document_type.'s')->where(['id' => $doc->document_id, 'receivable_account_id' => $document->to_account_id])
                ->update(['receivable_account_id' => $document->from_account_id]);
        }
    }

    /**
     * Each customer's balance in the account up to the date, from the books.
     *
     * @param  list<int>  $customers
     * @return array<int, array{0: string, 1: string}> customer id => [company currency, account currency]
     */
    public static function balances(int $companyId, int $accountId, string $date, array $customers): array
    {
        if (! $customers) {
            return [];
        }

        return DB::table('gl_entries')->where(['company_id' => $companyId, 'account_id' => $accountId, 'party_type' => 'customer', 'is_cancelled' => false])
            ->whereIn('party_id', $customers)->where('posting_date', '<=', $date)->groupBy('party_id')
            ->selectRaw('party_id, sum(debit) - sum(credit) as amount, sum(debit_in_account_currency) - sum(credit_in_account_currency) as in_account')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->party_id => [bcadd((string) $r->amount, '0', 3), bcadd((string) $r->in_account, '0', 3)]])->all();
    }

    /** Customers with a balance in the From account whose receivable account is now the To account (in the territory or the one customer, if chosen). */
    private function candidates(Company $company, int $from, int $to, string $date, array $data): Collection
    {
        $ids = DB::table('gl_entries')->where(['company_id' => $company->id, 'account_id' => $from, 'party_type' => 'customer', 'is_cancelled' => false])
            ->where('posting_date', '<=', $date)->groupBy('party_id')->havingRaw('sum(debit) - sum(credit) <> 0')->pluck('party_id');
        $customers = DB::table('customers')->whereIn('id', $ids)
            ->when(filled($data['customer_id'] ?? null), fn ($q) => $q->where('id', $data['customer_id']))
            ->when(filled($data['territory_id'] ?? null), fn ($q) => $q->whereIn('territory_id', Territories::withZones((int) $data['territory_id'])))
            ->orderBy('customer_name')->orderBy('id')->pluck('id');

        return $customers->filter(fn ($id) => PartyAccounts::receivable($company, (int) $id) === $to)->map(fn ($id) => (int) $id)->values();
    }
}
