<?php

namespace App\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\GlEntry;
use App\Models\Partner;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Closing a fiscal year (spec §6.1, like ERPNext's Period Closing Voucher):
 * every income and expense account is brought to zero and the year's profit
 * or loss goes to retained earnings, or to the partners' capital accounts
 * by their shares; partners' withdrawals are closed into their capital.
 */
class YearClosing
{
    /** @return Collection<int, string> account id => debit minus credit for the year, income and expense accounts only */
    public function balances(FiscalYear $year): Collection
    {
        return GlEntry::query()
            ->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['gl_entries.fiscal_year_id' => $year->id, 'gl_entries.is_cancelled' => false])
            ->whereIn('accounts.root_type', ['Income', 'Expense'])
            ->groupBy('gl_entries.account_id')
            ->selectRaw('gl_entries.account_id, sum(gl_entries.debit) - sum(gl_entries.credit) as balance')
            ->orderBy('gl_entries.account_id')
            ->pluck('balance', 'account_id')
            ->map(fn ($balance) => bcadd((string) $balance, '0', 3))
            ->reject(fn (string $balance) => bccomp($balance, '0', 3) === 0);
    }

    /** Income minus expenses; negative for a loss. */
    public function netProfit(FiscalYear $year): string
    {
        return bcmul($this->balances($year)->reduce(fn (string $sum, string $b) => bcadd($sum, $b, 3), '0'), '-1', 3);
    }

    /**
     * Where the result goes when it isn't split: a loss goes to the chart's
     * accumulated deficit account when it has one (Iraqi 2632), otherwise
     * everything goes to retained earnings.
     */
    public function resultAccountId(Company $company, string $netProfit): ?int
    {
        if (bccomp($netProfit, '0', 3) < 0 && ($deficit = ChartOfAccounts::role($company, 'accumulated_deficit'))) {
            return $deficit->id;
        }

        return $company->retained_earnings_account_id;
    }

    /** True when $accountId is one Zanix picks by itself, so it may be swapped when the result changes sign. */
    public function isAutomatic(Company $company, ?int $accountId): bool
    {
        return $accountId === null || in_array($accountId, array_filter([$company->retained_earnings_account_id, ChartOfAccounts::role($company, 'accumulated_deficit')?->id]), true);
    }

    /**
     * Each partner's withdrawals up to the year end, closed into their capital
     * account (usual practice; decided 2026-10-24).
     *
     * @return array<int, array{0: int, 1: int, 2: string}> [withdrawal account, capital account, balance]
     */
    public function withdrawals(Company $company, FiscalYear $year): array
    {
        $rows = [];
        foreach ($this->partners($company->id) as $partner) {
            if (! $partner->withdrawal_account_id || ! $partner->capital_account_id) {
                continue;
            }
            $balance = GlEntry::query()->where(['account_id' => $partner->withdrawal_account_id, 'is_cancelled' => false])
                ->where('posting_date', '<=', $year->year_end_date->toDateString())
                ->selectRaw('coalesce(sum(debit), 0) - coalesce(sum(credit), 0) as b')->value('b');
            $balance = bcadd((string) $balance, '0', 3);
            if (bccomp($balance, '0', 3) !== 0) {
                $rows[] = [$partner->withdrawal_account_id, $partner->capital_account_id, $balance];
            }
        }

        return $rows;
    }

    /** @return Collection<int, Partner> */
    public function partners(int $companyId): Collection
    {
        return Partner::query()->where(['company_id' => $companyId, 'is_enabled' => true])->orderBy('id')->get();
    }

    /**
     * Who receives the result: [account id => amount (positive = profit)].
     * Partner shares are cut to 3 decimals and the last partner gets what is
     * left, so the entry balances exactly.
     *
     * @return array<int, string>
     */
    public function receivers(Company $company, string $netProfit, bool $split, ?int $closingAccountId, string $field = 'split_among_partners'): array
    {
        if (! $split) {
            $accountId = $closingAccountId ?: $company->retained_earnings_account_id;
            if (! $accountId) {
                throw ValidationException::withMessages(['closing_account_id' => __('Choose the closing account (usually Retained Earnings), or set the retained earnings account on company :company.', ['company' => $company->name])]);
            }

            return [$accountId => $netProfit];
        }

        $partners = $this->partners($company->id);
        if ($partners->isEmpty()) {
            throw ValidationException::withMessages([$field => __(':company has no partners. Add them under Accounting → Partner, or untick "Split Among Partners".', ['company' => $company->name])]);
        }

        $total = $partners->reduce(fn (string $sum, Partner $p) => bcadd($sum, (string) $p->share_percent, 9), '0');
        if (bccomp($total, '100', 9) !== 0) {
            throw ValidationException::withMessages([$field => __('The partners\' shares add up to :total%, not 100%. Correct them under Accounting → Partner (:list).', [
                'total' => rtrim(rtrim($total, '0'), '.'),
                'list' => $partners->map(fn (Partner $p) => $p->partner_name.' '.rtrim(rtrim((string) $p->share_percent, '0'), '.').'%')->join(', '),
            ])]);
        }

        $receivers = [];
        $left = $netProfit;
        foreach ($partners->values() as $i => $partner) {
            $amount = $i === $partners->count() - 1 ? $left : bcdiv(bcmul($netProfit, (string) $partner->share_percent, 9), '100', 3);
            $receivers[$partner->capital_account_id] = bcadd($receivers[$partner->capital_account_id] ?? '0', $amount, 3);
            $left = bcsub($left, $amount, 3);
        }

        return $receivers;
    }

    /**
     * The closing entry's lines for the general ledger.
     *
     * @return list<array{account_id: int, debit: string, credit: string, cost_center_id: ?int, remarks: string}>
     */
    public function lines(Company $company, FiscalYear $year, bool $split, ?int $closingAccountId): array
    {
        $balances = $this->balances($year);
        $net = bcmul($balances->reduce(fn (string $sum, string $b) => bcadd($sum, $b, 3), '0'), '-1', 3);
        $remark = __('Closing fiscal year :year', ['year' => $year->year_name]);
        $line = fn (int $account, string $amount) => [
            'account_id' => $account,
            'debit' => bccomp($amount, '0', 3) > 0 ? $amount : '0',
            'credit' => bccomp($amount, '0', 3) < 0 ? bcmul($amount, '-1', 3) : '0',
            'cost_center_id' => $company->default_cost_center_id,
            'remarks' => $remark,
        ];

        $lines = $balances->map(fn (string $balance, int $account) => $line($account, bcmul($balance, '-1', 3)))->values()->all();

        if (bccomp($net, '0', 3) !== 0) {
            foreach ($this->receivers($company, $net, $split, $closingAccountId) as $account => $amount) {
                $lines[] = $line($account, bcmul($amount, '-1', 3));
            }
        }

        foreach ($this->withdrawals($company, $year) as [$withdrawal, $capital, $balance]) {
            $lines[] = $line($withdrawal, bcmul($balance, '-1', 3));
            $lines[] = $line($capital, $balance);
        }

        return $lines;
    }

    /** The open year to point people to: the one covering today, else the nearest open one. */
    public static function openYear(int $companyId): ?FiscalYear
    {
        $today = now()->toDateString();

        return FiscalYear::query()->where(['company_id' => $companyId, 'is_closed' => false])
            ->orderByRaw('case when year_start_date <= ? and year_end_date >= ? then 0 when year_start_date > ? then 1 else 2 end', [$today, $today, $today])
            ->orderBy('year_start_date')->first();
    }

    public static function checkClosingAccount(?Account $account, int $companyId): void
    {
        if ($account && ($account->company_id !== $companyId || $account->is_group || $account->root_type !== 'Equity')) {
            throw ValidationException::withMessages(['closing_account_id' => __('The closing account must be an equity account of this company that is not a group, for example Retained Earnings.')]);
        }
    }
}
