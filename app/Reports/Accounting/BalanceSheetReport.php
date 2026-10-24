<?php

namespace App\Reports\Accounting;

use App\Accounting\ExchangeRates;
use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Carbon;

/**
 * Balance sheet (statement of financial position, spec §6.1) as of a date,
 * laid out by the company's chart: an Iraqi-chart company gets the Iraqi
 * groups, codes and Arabic names. A result not yet closed into retained
 * earnings is shown on its own line, so both sides are equal.
 */
class BalanceSheetReport extends AccountingReport
{
    public static function key(): string
    {
        return 'balance-sheet';
    }

    public function label(): string
    {
        return __('Balance Sheet');
    }

    public function description(): string
    {
        return __('What the company owns, owes and its equity on a date; both sides are always equal.');
    }

    public function orientation(): string
    {
        return 'P';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            DatePicker::make('to_date')->label(__('As of'))->required()->live(onBlur: true),
            ...$this->presentationFields(),
            Toggle::make('compare')->label(__('Compare with a year earlier'))->live(),
        ];
    }

    public function defaults(User $user): array
    {
        $base = $this->baseDefaults($user);

        return ['company_id' => $base['company_id'], 'to_date' => min(now()->toDateString(), $base['to_date']), 'compare' => false] + $this->presentationDefaults($base['company_id']);
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $date = Carbon::parse($filters['to_date'] ?? now())->toDateString();
        $dates = ['amount' => $date] + (! empty($filters['compare']) ? ['previous' => self::yearEarlier($date)] : []);
        $accounts = $this->accounts($company);

        $columns = $rates = $notes = $results = [];
        $presentation = null;
        foreach ($dates as $key => $at) {
            $own = $this->ownBalances($company, null, $at);
            $columns[$key] = $this->rollUp($accounts, $own);
            $presentation = $this->presentation($company, $filters, $at);
            $rates[$key] = $presentation['rate'];
            $presentation['note'] && $notes[] = $presentation['note'];

            // Income and expenses not yet closed into retained earnings: profit is a credit.
            $results[$key] = bcmul($accounts->whereIn('root_type', ['Income', 'Expense'])
                ->reduce(fn (string $sum, $a) => bcadd($sum, $own[$a->id] ?? '0', 3), '0'), '-1', 3);
        }

        $assets = $this->section(__('Assets'), $accounts, ['Asset'], $columns, false, $filters['level'] ?? '3', $rates);
        $claims = $this->section(__('Liabilities and Equity'), $accounts, ['Liability', 'Equity'], $columns, true, $filters['level'] ?? '3', $rates);

        $resultRow = ['account' => __('Profit or loss not yet closed'), '_indent' => 1];
        $claimsTotal = $claims['totals'];
        foreach ($results as $key => $result) {
            $converted = ExchangeRates::convert($result, $rates[$key]);
            $resultRow[$key] = $converted;
            $claimsTotal[$key] = bcadd($claimsTotal[$key], $converted, 3);
        }
        $hasResult = collect($results)->contains(fn ($r) => bccomp($r, '0', 3) !== 0);

        $label = fn (string $text) => ['account' => $text, '_bold' => true];
        $rows = [
            ...$assets['rows'],
            $label(__('Total assets')) + $assets['totals'],
            ['account' => ''],
            ...$claims['rows'],
            ...($hasResult ? [$resultRow] : []),
        ];

        foreach ($dates as $key => $at) {
            if ($rates[$key] === '1' && bccomp($assets['totals'][$key], $claimsTotal[$key], 3) !== 0) {
                $notes[] = __('Assets and liabilities plus equity differ by :amount on :date. Please report this; postings always balance.', ['amount' => ltrim(bcsub($assets['totals'][$key], $claimsTotal[$key], 3), '-'), 'date' => $at]);
            }
        }

        return new ReportResult(
            columns: [
                ['key' => 'account', 'label' => __('Account')],
                ['key' => 'amount', 'label' => $date, 'type' => 'currency'],
                ...(isset($dates['previous']) ? [['key' => 'previous', 'label' => $dates['previous'], 'type' => 'currency']] : []),
            ],
            rows: $rows,
            totals: ['account' => __('Total liabilities and equity')] + $claimsTotal,
            decimals: $presentation['decimals'],
            currency: $presentation['currency']?->code,
            notes: array_values(array_unique($notes)),
            subtitle: $company->name.' · '.__('As of :date', ['date' => $date]),
        );
    }
}
