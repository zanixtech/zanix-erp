<?php

namespace App\Reports\Accounting;

use App\Accounting\FiscalYears;
use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\GlEntry;
use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Trial balance (spec §6.1): for each account, the opening balance, the
 * period's debits and credits, and the closing balance, rolled up through
 * the chart. Income and expense accounts open at zero at the start of the
 * fiscal year; any result of earlier years that were not closed is shown on
 * its own line so the columns still balance.
 */
class TrialBalanceReport extends AccountingReport
{
    private const PROFIT_AND_LOSS = ['Income', 'Expense'];

    public static function key(): string
    {
        return 'trial-balance';
    }

    public function label(): string
    {
        return __('Trial Balance');
    }

    public function description(): string
    {
        return __('Opening balance, movements and closing balance of every account; total debits equal total credits.');
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user)->afterStateUpdated(fn (Set $set) => $set('fiscal_year_id', null)),
            Select::make('fiscal_year_id')->label(__('Fiscal Year'))->live()
                ->options(fn (Get $get) => FiscalYear::query()->where('company_id', $get('company_id'))->orderByDesc('year_start_date')->pluck('year_name', 'id')->all())
                ->afterStateUpdated(function (?string $state, Set $set) {
                    if ($year = $state ? FiscalYear::query()->find($state) : null) {
                        $set('from_date', $year->year_start_date->toDateString());
                        $set('to_date', $year->year_end_date->toDateString());
                    }
                }),
            ...$this->dateFields(),
            Toggle::make('include_closing')->label(__('Include the year-closing entry'))->live()
                ->helperText(__('Off: income and expense accounts show the year\'s figures even after the year is closed.')),
            Toggle::make('show_zero')->label(__('Show accounts with no balance'))->live(),
        ];
    }

    public function defaults(User $user): array
    {
        $base = $this->baseDefaults($user);
        $year = $base['company_id'] ? app(FiscalYears::class)->for($base['company_id'], now()) : null;

        return $base + ['fiscal_year_id' => $year?->id, 'include_closing' => false, 'show_zero' => false];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $yearStart = app(FiscalYears::class)->for($company->id, $from)?->year_start_date?->toDateString() ?? $from;
        $includeClosing = (bool) ($filters['include_closing'] ?? false);
        $accounts = $this->accounts($company);

        $period = $includeClosing ? 'gl_entries.posting_date >= ?' : "gl_entries.posting_date >= ? and gl_entries.voucher_type <> 'year_closing'";
        $figures = GlEntry::query()
            ->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['gl_entries.company_id' => $company->id, 'gl_entries.is_cancelled' => false])
            ->where('gl_entries.posting_date', '<=', $to)
            ->groupBy('gl_entries.account_id')
            ->selectRaw('gl_entries.account_id,
                coalesce(sum(case when gl_entries.posting_date < ? and (accounts.root_type not in (?, ?) or gl_entries.posting_date >= ?) then gl_entries.debit - gl_entries.credit end), 0) as opening,
                coalesce(sum(case when gl_entries.posting_date < ? and accounts.root_type in (?, ?) then gl_entries.debit - gl_entries.credit end), 0) as earlier_result,
                coalesce(sum(case when '.$period.' then gl_entries.debit end), 0) as debit,
                coalesce(sum(case when '.$period.' then gl_entries.credit end), 0) as credit',
                [$from, ...self::PROFIT_AND_LOSS, $yearStart, $yearStart, ...self::PROFIT_AND_LOSS, $from, $from])
            ->get()->keyBy('account_id');

        // Own figures per account, then rolled up into every group above it.
        $own = [];
        foreach ($accounts as $account) {
            $f = $figures->get($account->id);
            $own[$account->id] = array_map(fn ($v) => bcadd((string) $v, '0', 3), ['opening' => $f->opening ?? 0, 'debit' => $f->debit ?? 0, 'credit' => $f->credit ?? 0]);
        }
        $earlierResult = $figures->reduce(fn (string $sum, $f) => bcadd($sum, (string) $f->earlier_result, 3), '0');

        $rolled = $own;
        $byId = $accounts->keyBy('id');
        foreach ($accounts as $account) {
            for ($parent = $account->parent_account_id, $guard = 0; $parent && $guard < 20; $parent = $byId->get($parent)?->parent_account_id, $guard++) {
                foreach (['opening', 'debit', 'credit'] as $k) {
                    $rolled[$parent][$k] = bcadd($rolled[$parent][$k], $own[$account->id][$k], 3);
                }
            }
        }

        $depth = fn (Account $a) => (function () use ($a, $byId) {
            $d = 0;
            for ($p = $a->parent_account_id; $p && $d < 20; $p = $byId->get($p)?->parent_account_id) {
                $d++;
            }

            return $d;
        })();

        $showZero = (bool) ($filters['show_zero'] ?? false);
        $rows = [];
        $totals = array_fill_keys(['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'], '0');

        foreach ($accounts as $account) {
            $r = $rolled[$account->id];
            if (! $showZero && ! bccomp($r['opening'], '0', 3) && ! bccomp($r['debit'], '0', 3) && ! bccomp($r['credit'], '0', 3)) {
                continue;
            }
            $row = $this->row($account->label(), $r['opening'], $r['debit'], $r['credit']) + ['_indent' => $depth($account), '_bold' => $account->is_group];
            $rows[] = $row;
            if (! $account->is_group) {
                foreach ($totals as $k => $v) {
                    $totals[$k] = bcadd($v, (string) ($row[$k] ?? '0'), 3);
                }
            }
        }

        if (bccomp($earlierResult, '0', 3) !== 0) {
            $row = $this->row(__('Result of earlier years not yet closed'), $earlierResult, '0', '0') + ['_indent' => 0, '_bold' => true];
            $rows[] = $row;
            foreach ($totals as $k => $v) {
                $totals[$k] = bcadd($v, (string) ($row[$k] ?? '0'), 3);
            }
        }

        $notes = [];
        foreach ([['opening_debit', 'opening_credit'], ['debit', 'credit'], ['closing_debit', 'closing_credit']] as [$d, $c]) {
            if (bccomp($totals[$d], $totals[$c], 3) !== 0) {
                $notes[] = __('Debits and credits differ by :amount. Please report this with the reference shown here; postings always balance.', ['amount' => ltrim(bcsub($totals[$d], $totals[$c], 3), '-')]);
                break;
            }
        }

        return new ReportResult(
            columns: [
                ['key' => 'account', 'label' => __('Account')],
                ['key' => 'opening_debit', 'label' => __('Opening (Dr)'), 'type' => 'currency'],
                ['key' => 'opening_credit', 'label' => __('Opening (Cr)'), 'type' => 'currency'],
                ['key' => 'debit', 'label' => __('Debit'), 'type' => 'currency'],
                ['key' => 'credit', 'label' => __('Credit'), 'type' => 'currency'],
                ['key' => 'closing_debit', 'label' => __('Closing (Dr)'), 'type' => 'currency'],
                ['key' => 'closing_credit', 'label' => __('Closing (Cr)'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['account' => __('Total')] + $totals,
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            notes: $notes,
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }

    /** @return array<string, ?string> */
    private function row(string $label, string $opening, string $debit, string $credit): array
    {
        $closing = bcadd($opening, bcsub($debit, $credit, 3), 3);
        $side = fn (string $net, bool $debitSide) => ($debitSide ? bccomp($net, '0', 3) > 0 : bccomp($net, '0', 3) < 0) ? ltrim($net, '-') : null;
        $nz = fn (string $v) => bccomp($v, '0', 3) ? $v : null;

        return [
            'account' => $label,
            'opening_debit' => $side($opening, true), 'opening_credit' => $side($opening, false),
            'debit' => $nz($debit), 'credit' => $nz($credit),
            'closing_debit' => $side($closing, true), 'closing_credit' => $side($closing, false),
        ];
    }
}
