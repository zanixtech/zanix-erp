<?php

namespace App\Reports\Accounting;

use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\Toggle;

/**
 * Income statement (profit and loss, spec §6.1) for a period, laid out by the
 * company's chart. Year-closing entries are left out, so a closed year still
 * shows what it earned and spent.
 */
class IncomeStatementReport extends AccountingReport
{
    public static function key(): string
    {
        return 'income-statement';
    }

    public function label(): string
    {
        return __('Income Statement');
    }

    public function description(): string
    {
        return __('Income, expenses and the profit or loss for a period.');
    }

    public function orientation(): string
    {
        return 'P';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            ...$this->dateFields(),
            ...$this->presentationFields(),
            Toggle::make('compare')->label(__('Compare with a year earlier'))->live(),
        ];
    }

    public function defaults(User $user): array
    {
        $base = $this->baseDefaults($user);

        return $base + ['compare' => false] + $this->presentationDefaults($base['company_id']);
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $periods = ['amount' => [$from, $to]] + (! empty($filters['compare']) ? ['previous' => [self::yearEarlier($from), self::yearEarlier($to)]] : []);
        $accounts = $this->accounts($company);

        $columns = $rates = $notes = [];
        $presentation = null;
        foreach ($periods as $key => [$start, $end]) {
            $columns[$key] = $this->rollUp($accounts, $this->ownBalances($company, $start, $end, withClosing: false));
            $presentation = $this->presentation($company, $filters, $end);
            $rates[$key] = $presentation['rate'];
            $presentation['note'] && $notes[] = $presentation['note'];
        }

        $level = $filters['level'] ?? '3';
        $income = $this->section(__('Income'), $accounts, ['Income'], $columns, true, $level, $rates);
        $expenses = $this->section(__('Expenses'), $accounts, ['Expense'], $columns, false, $level, $rates);
        $net = collect($income['totals'])->map(fn (string $v, string $key) => bcsub($v, $expenses['totals'][$key], 3))->all();

        $label = fn (string $text) => ['account' => $text, '_bold' => true];

        return new ReportResult(
            columns: [
                ['key' => 'account', 'label' => __('Account')],
                ['key' => 'amount', 'label' => $from.' – '.$to, 'type' => 'currency'],
                ...(isset($periods['previous']) ? [['key' => 'previous', 'label' => implode(' – ', $periods['previous']), 'type' => 'currency']] : []),
            ],
            rows: [
                ...$income['rows'],
                $label(__('Total income')) + $income['totals'],
                ['account' => ''],
                ...$expenses['rows'],
                $label(__('Total expenses')) + $expenses['totals'],
            ],
            totals: ['account' => __('Net profit (loss)')] + $net,
            decimals: $presentation['decimals'],
            currency: $presentation['currency']?->code,
            notes: array_values(array_unique($notes)),
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }
}
