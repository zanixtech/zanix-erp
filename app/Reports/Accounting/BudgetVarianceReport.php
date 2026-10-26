<?php

namespace App\Reports\Accounting;

use App\Accounting\Budgets;
use App\Accounting\FiscalYears;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\FiscalYear;
use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Budget against actual spending per cost centre and account (spec §6.1). */
class BudgetVarianceReport extends AccountingReport
{
    public static function key(): string
    {
        return 'budget-vs-actual';
    }

    public function label(): string
    {
        return __('Budget vs Actual');
    }

    public function description(): string
    {
        return __('How much of each submitted budget has been spent, and what is left.');
    }

    public function docType(): string
    {
        return 'budget';
    }

    public function orientation(): string
    {
        return 'P';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user)->afterStateUpdated(fn (Set $set) => $set('fiscal_year_id', null)),
            Select::make('fiscal_year_id')->label(__('Fiscal Year'))->required()->live()
                ->options(fn (Get $get) => FiscalYear::query()->where('company_id', $get('company_id'))->orderByDesc('year_start_date')->pluck('year_name', 'id')->all()),
            Select::make('cost_center_id')->label(__('Cost Center'))->live()
                ->options(fn (Get $get) => CostCenter::query()->where('company_id', $get('company_id'))->orderBy('cost_center_name')->pluck('cost_center_name', 'id')->all()),
        ];
    }

    public function defaults(User $user): array
    {
        $base = $this->baseDefaults($user);

        return ['company_id' => $base['company_id'], 'fiscal_year_id' => $base['company_id'] ? app(FiscalYears::class)->for($base['company_id'], now())?->id : null, 'cost_center_id' => null];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $year = FiscalYear::query()->where('company_id', $company->id)->find($filters['fiscal_year_id'] ?? null);
        if (! $year) {
            throw ValidationException::withMessages(['fiscal_year_id' => __('Choose a fiscal year.')]);
        }

        $budgets = app(Budgets::class);
        $accounts = Account::query()->where('company_id', $company->id)->get(['id', 'parent_account_id', 'account_number', 'account_name'])->keyBy('id');
        $children = $accounts->groupBy('parent_account_id');
        $centers = CostCenter::query()->where('company_id', $company->id)->pluck('cost_center_name', 'id');

        $lines = DB::table('budgets')->join('budget_accounts', fn ($j) => $j->on('budget_accounts.parent_id', '=', 'budgets.id')->where('budget_accounts.parent_type', 'budget'))
            ->where(['budgets.company_id' => $company->id, 'budgets.fiscal_year_id' => $year->id, 'budgets.docstatus' => 1])
            ->when(filled($filters['cost_center_id'] ?? null), fn ($q) => $q->where('budgets.cost_center_id', $filters['cost_center_id']))
            ->orderBy('budgets.cost_center_id')->orderBy('budget_accounts.idx')
            ->get(['budgets.id as budget_id', 'budgets.name', 'budgets.cost_center_id', 'budgets.action_if_exceeded', 'budget_accounts.account_id', 'budget_accounts.budget_amount']);

        $rows = [];
        $totals = ['budget' => '0', 'actual' => '0', 'remaining' => '0'];
        foreach ($lines as $line) {
            $budget = bcadd((string) $line->budget_amount, '0', 3);
            $actual = $budgets->actual($company->id, $year, (int) $line->cost_center_id, $budgets->covered((int) $line->account_id, $children));
            $remaining = bcsub($budget, $actual, 3);
            $rows[] = [
                'cost_center' => $centers->get($line->cost_center_id),
                'account' => $accounts->get($line->account_id)?->label(),
                'budget' => $budget, 'actual' => $actual, 'remaining' => $remaining,
                'used' => bccomp($budget, '0', 3) ? bcdiv(bcmul($actual, '100', 3), $budget, 1).'%' : '',
                'voucher' => $line->name,
                '_url' => EditDocument::getUrl(['doctype' => 'budget', 'id' => $line->budget_id]),
            ];
            $totals = ['budget' => bcadd($totals['budget'], $budget, 3), 'actual' => bcadd($totals['actual'], $actual, 3), 'remaining' => bcadd($totals['remaining'], $remaining, 3)];
        }

        return new ReportResult(
            columns: [
                ['key' => 'cost_center', 'label' => __('Cost Center')],
                ['key' => 'account', 'label' => __('Account')],
                ['key' => 'budget', 'label' => __('Budget'), 'type' => 'currency'],
                ['key' => 'actual', 'label' => __('Actual'), 'type' => 'currency'],
                ['key' => 'remaining', 'label' => __('Remaining'), 'type' => 'currency'],
                ['key' => 'used', 'label' => __('Used')],
                ['key' => 'voucher', 'label' => __('Budget')],
            ],
            rows: $rows,
            totals: ['cost_center' => __('Total')] + $totals,
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            subtitle: $company->name.' · '.__('Fiscal year :year', ['year' => $year->year_name]),
        );
    }
}
