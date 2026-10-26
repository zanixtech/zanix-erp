<?php

namespace App\Accounting;

use App\Models\Account;
use App\Models\CostCenter;
use App\Models\FiscalYear;
use App\Models\GlEntry;
use App\Printing\Money;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Budget limits (spec §6.1): spending posted to an expense account and cost
 * centre is checked against the submitted budget for that fiscal year. A
 * group account in a budget covers every account inside it.
 */
class Budgets
{
    /**
     * @param  list<array{account_id: int, debit?: string, credit?: string, cost_center_id?: ?int}>  $lines
     */
    public function check(int $companyId, FiscalYear $year, array $lines): void
    {
        $costCenters = array_values(array_unique(array_filter(array_column($lines, 'cost_center_id'))));
        if (! $costCenters) {
            return;
        }

        $budgets = DB::table('budgets')->where(['company_id' => $companyId, 'fiscal_year_id' => $year->id, 'docstatus' => 1])
            ->whereIn('cost_center_id', $costCenters)->get(['id', 'name', 'cost_center_id', 'action_if_exceeded']);
        if ($budgets->isEmpty()) {
            return;
        }

        $accounts = Account::query()->where('company_id', $companyId)->get(['id', 'parent_account_id', 'account_number', 'account_name', 'root_type'])->keyBy('id');
        $children = $accounts->groupBy('parent_account_id');
        $decimals = (int) DB::table('companies')->join('currencies', 'currencies.id', '=', 'companies.default_currency_id')->where('companies.id', $companyId)->value('fraction_digits');
        $currency = DB::table('companies')->join('currencies', 'currencies.id', '=', 'companies.default_currency_id')->where('companies.id', $companyId)->value('code');

        foreach ($budgets as $budget) {
            $rows = DB::table('budget_accounts')->where(['parent_type' => 'budget', 'parent_id' => $budget->id])->get(['account_id', 'budget_amount']);
            foreach ($rows as $row) {
                $covered = $this->covered((int) $row->account_id, $children);
                $new = collect($lines)->filter(fn ($l) => (int) ($l['cost_center_id'] ?? 0) === (int) $budget->cost_center_id && in_array((int) $l['account_id'], $covered, true))
                    ->reduce(fn (string $sum, $l) => bcadd($sum, bcsub((string) ($l['debit'] ?? '0'), (string) ($l['credit'] ?? '0'), 3), 3), '0');
                if (bccomp($new, '0', 3) <= 0) {
                    continue;
                }

                $spent = $this->actual($companyId, $year, (int) $budget->cost_center_id, $covered);
                $after = bcadd($spent, $new, 3);
                if (bccomp($after, (string) $row->budget_amount, 3) <= 0) {
                    continue;
                }

                $message = __('This entry takes :account in cost center :center to :after :currency, over its :year budget of :budget by :over (budget :name).', [
                    'account' => $accounts->get($row->account_id)?->label(), 'center' => CostCenter::query()->whereKey($budget->cost_center_id)->value('cost_center_name'),
                    'after' => Money::format($after, $decimals), 'currency' => $currency, 'year' => $year->year_name,
                    'budget' => Money::format((string) $row->budget_amount, $decimals), 'over' => Money::format(bcsub($after, (string) $row->budget_amount, 3), $decimals), 'name' => $budget->name,
                ]);

                if ($budget->action_if_exceeded === 'Stop') {
                    throw ValidationException::withMessages(['accounts' => $message.' '.__('Reduce the amount, or ask whoever manages budgets to raise it.')]);
                }
                if (! app()->runningInConsole() || app()->runningUnitTests()) {
                    Notification::make()->warning()->title(__('Over budget'))->body($message)->persistent()->send();
                }
            }
        }
    }

    /** Spent so far in the year: debits minus credits, without year-closing entries. */
    public function actual(int $companyId, FiscalYear $year, int $costCenterId, array $accountIds): string
    {
        $sum = GlEntry::query()->where(['company_id' => $companyId, 'fiscal_year_id' => $year->id, 'cost_center_id' => $costCenterId, 'is_cancelled' => false])
            ->whereIn('account_id', $accountIds)->where('voucher_type', '<>', 'year_closing')
            ->selectRaw('coalesce(sum(debit), 0) - coalesce(sum(credit), 0) as s')->value('s');

        return bcadd((string) $sum, '0', 3);
    }

    /** @return list<int> the account and every account inside it */
    public function covered(int $accountId, Collection $children): array
    {
        $ids = [$accountId];
        foreach ($children->get($accountId, []) as $child) {
            array_push($ids, ...$this->covered($child->id, $children));
        }

        return $ids;
    }
}
