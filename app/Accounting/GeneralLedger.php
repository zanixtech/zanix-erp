<?php

namespace App\Accounting;

use App\Accounting\Taxes\TaxCalculator;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Models\GlEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The general ledger (spec §6.1). Postings must balance exactly in the
 * company's currency (no rounding, no round-off account) and stay within the
 * cost centre's budget; cancelling adds mirror entries and marks both sides
 * cancelled, never deleting anything.
 */
class GeneralLedger
{
    public function __construct(private readonly FiscalYears $fiscalYears, private readonly ExchangeRates $rates) {}

    /**
     * @param  list<array{account_id: int, debit?: string, credit?: string, debit_in_account_currency?: string,
     *     credit_in_account_currency?: string, exchange_rate?: string, cost_center_id?: ?int, remarks?: ?string, voucher_detail_id?: ?int,
     *     party_type?: ?string, party_id?: ?int}>  $lines
     */
    public function post(Document $voucher, int $companyId, string $postingDate, array $lines, ?User $user = null): void
    {
        $year = $this->fiscalYears->requireOpen($companyId, $postingDate);
        $company = Company::query()->with('defaultCurrency')->findOrFail($companyId);
        $accounts = Account::query()->whereIn('id', array_column($lines, 'account_id'))->get()->keyBy('id');

        $debit = $credit = '0';
        foreach ($lines as $line) {
            $account = $accounts->get($line['account_id']);
            $this->checkAccount($account, $companyId);
            $debit = bcadd($debit, (string) ($line['debit'] ?? '0'), 3);
            $credit = bcadd($credit, (string) ($line['credit'] ?? '0'), 3);
        }

        if (bccomp($debit, $credit, 3) !== 0) {
            throw ValidationException::withMessages(['accounts' => __('Debit (:debit) and credit (:credit) must be equal; they differ by :difference :currency. Amounts are never rounded, so adjust a line.', [
                'debit' => $debit, 'credit' => $credit, 'difference' => ltrim(bcsub($debit, $credit, 3), '-'), 'currency' => $company->defaultCurrency?->code,
            ])]);
        }

        if ($voucher->docType()->name !== 'year_closing') {
            app(Budgets::class)->check($companyId, $year, $lines);
        }

        foreach ($lines as $line) {
            $account = $accounts->get($line['account_id']);
            $line = $this->inAccountCurrency($line, $account, $company, $voucher, $postingDate);
            GlEntry::query()->create([
                'company_id' => $companyId,
                'posting_date' => $postingDate,
                'fiscal_year_id' => $year->id,
                'account_id' => $account->id,
                'cost_center_id' => $line['cost_center_id'] ?? null,
                'debit' => $line['debit'] ?? '0',
                'credit' => $line['credit'] ?? '0',
                'account_currency_id' => $account->account_currency_id ?? $company->default_currency_id,
                'debit_in_account_currency' => $line['debit_in_account_currency'] ?? $line['debit'] ?? '0',
                'credit_in_account_currency' => $line['credit_in_account_currency'] ?? $line['credit'] ?? '0',
                'exchange_rate' => $line['exchange_rate'] ?? '1',
                'voucher_type' => $voucher->docType()->name,
                'voucher_id' => $voucher->getKey(),
                'voucher_no' => (string) ($voucher->getAttribute('name') ?? $voucher->getKey()),
                'voucher_detail_id' => $line['voucher_detail_id'] ?? null,
                'remarks' => $line['remarks'] ?? null,
                'party_type' => $line['party_type'] ?? null,
                'party_id' => $line['party_id'] ?? null,
                'created_by' => $user?->id,
            ]);
        }
    }

    /**
     * A line given only in the company's currency, on an account kept in
     * another one: its amount in the account's currency, at the document's own
     * rate when it is in that currency, else at the day's. Without this,
     * dinars would be written down as dollars.
     */
    private function inAccountCurrency(array $line, Account $account, Company $company, Document $voucher, string $date): array
    {
        $currency = (int) ($account->account_currency_id ?: $company->default_currency_id);
        if ($currency === (int) $company->default_currency_id || isset($line['debit_in_account_currency']) || isset($line['credit_in_account_currency'])) {
            return $line;
        }
        $own = (int) $voucher->getAttribute('currency_id') === $currency ? (string) $voucher->getAttribute('conversion_rate') : '';
        $rate = $own !== '' && bccomp($own, '0', 9) > 0 ? $own : $this->rates->rate($company->id, $currency, (int) $company->default_currency_id, $date, 'accounts')['rate'];
        $convert = fn (string $amount) => TaxCalculator::round(bcdiv($amount, $rate, 12));

        return ['debit_in_account_currency' => $convert((string) ($line['debit'] ?? '0')), 'credit_in_account_currency' => $convert((string) ($line['credit'] ?? '0')), 'exchange_rate' => $rate] + $line;
    }

    /** Reverses everything a document posted (spec §6.1: reversed, never deleted). */
    public function reverse(Document $voucher, ?User $user = null): void
    {
        $entries = GlEntry::query()->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->getKey(), 'is_cancelled' => false])->get();

        if ($entries->isEmpty()) {
            return;
        }

        // The bank has confirmed this money on a reconciled statement: that comes first.
        $statements = DB::table('bank_statement_lines')->join('bank_statements', 'bank_statements.id', '=', 'bank_statement_lines.parent_id')
            ->where(['bank_statement_lines.parent_type' => 'bank_statement', 'bank_statements.docstatus' => 1])
            ->whereIn('bank_statement_lines.gl_entry_id', $entries->pluck('id'))->pluck('bank_statements.name')->unique();
        if ($statements->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __(':name is matched on bank statement :statements. Cancel the statement first, then this.', ['name' => $entries->first()->voucher_no, 'statements' => $statements->join(', ')])]);
        }

        // A customer balance transfer has since moved this amount to another account: reversing it here would leave it in both.
        $transfers = collect();
        foreach ($entries->where('party_type', 'customer')->groupBy(fn ($e) => $e->account_id.'-'.$e->party_id) as $group) {
            $transfers = $transfers->merge(DB::table('gl_entries')->where(['voucher_type' => 'customer_balance_transfer', 'is_cancelled' => false, 'party_type' => 'customer',
                'account_id' => $group->first()->account_id, 'party_id' => $group->first()->party_id])->where('id', '>', $group->min('id'))
                ->where('voucher_id', '!=', $voucher->docType()->name === 'customer_balance_transfer' ? $voucher->getKey() : 0)->pluck('voucher_no'));
        }
        if ($transfers->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('The customer\'s balance was moved to another account after :name, by :transfers. Cancel the transfer first, then this.', [
                'name' => $entries->first()->voucher_no, 'transfers' => $transfers->unique()->join(', ')])]);
        }

        $this->fiscalYears->requireOpen($entries->first()->company_id, $entries->first()->posting_date, cancelling: true);

        foreach ($entries as $entry) {
            GlEntry::query()->create([
                ...$entry->only(['company_id', 'posting_date', 'fiscal_year_id', 'account_id', 'cost_center_id', 'account_currency_id', 'exchange_rate',
                    'voucher_type', 'voucher_id', 'voucher_no', 'voucher_detail_id', 'party_type', 'party_id']),
                'debit' => $entry->credit, 'credit' => $entry->debit,
                'debit_in_account_currency' => $entry->credit_in_account_currency, 'credit_in_account_currency' => $entry->debit_in_account_currency,
                'remarks' => __('Cancelled :name', ['name' => $entry->voucher_no]),
                'is_cancelled' => true,
                'created_by' => $user?->id,
            ]);
        }

        GlEntry::query()->whereIn('id', $entries->pluck('id'))->update(['is_cancelled' => true]);
    }

    private function checkAccount(?Account $account, int $companyId): void
    {
        if (! $account || $account->company_id !== $companyId) {
            throw ValidationException::withMessages(['accounts' => __('An account in this entry belongs to another company. Choose an account of this company.')]);
        }
        if ($account->is_group) {
            throw ValidationException::withMessages(['accounts' => __(':account is a group account; entries go to the accounts inside it. Choose one of those.', ['account' => $account->label()])]);
        }
        if (! $account->is_enabled) {
            throw ValidationException::withMessages(['accounts' => __(':account is disabled. Enable it, or choose another account.', ['account' => $account->label()])]);
        }
    }
}
