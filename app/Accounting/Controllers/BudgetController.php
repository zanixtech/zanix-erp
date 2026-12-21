<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A budget per cost centre and fiscal year (spec §6.1); limits apply once it is submitted. */
class BudgetController extends DocumentController
{
    public function prepare(array $data): array
    {
        $data['total_budget'] = collect($data['accounts'] ?? [])
            ->reduce(fn (string $sum, $row) => bcadd($sum, Decimal::is($row['budget_amount'] ?? null) ? (string) $row['budget_amount'] : '0', 3), '0');

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $companyId = (int) $data['company_id'];
        $errors = [];

        if (FiscalYear::query()->whereKey($data['fiscal_year_id'])->value('company_id') !== $companyId) {
            $errors['fiscal_year_id'] = __('This fiscal year belongs to another company.');
        }
        if (CostCenter::query()->whereKey($data['cost_center_id'])->value('company_id') !== $companyId) {
            $errors['cost_center_id'] = __('This cost center belongs to another company.');
        }

        $accounts = Account::query()->whereIn('id', array_column($data['accounts'] ?? [], 'account_id'))->get()->keyBy('id');
        $seen = [];
        foreach ($data['accounts'] ?? [] as $i => $row) {
            $n = $i + 1;
            $account = $accounts->get($row['account_id'] ?? null);
            if (! $account || $account->company_id !== $companyId || $account->root_type !== 'Expense') {
                $errors["accounts.{$i}.account_id"] = __('Row :n: choose an expense account of this company.', ['n' => $n]);
            } elseif (isset($seen[$account->id])) {
                $errors["accounts.{$i}.account_id"] = __('Row :n: :account is already in row :first. Put its whole budget on one row.', ['n' => $n, 'account' => $account->label(), 'first' => $seen[$account->id]]);
            } else {
                $seen[$account->id] = $n;
            }
            if (! Decimal::is($row['budget_amount'] ?? null) || bccomp((string) $row['budget_amount'], '0', 3) <= 0) {
                $errors["accounts.{$i}.budget_amount"] = __('Row :n: the budget must be more than 0.', ['n' => $n]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        $other = DB::table('budgets')->where(['company_id' => $document->company_id, 'fiscal_year_id' => $document->fiscal_year_id, 'cost_center_id' => $document->cost_center_id, 'docstatus' => 1])
            ->where('id', '<>', $document->getKey())->value('name');

        if ($other) {
            throw ValidationException::withMessages(['cost_center_id' => __('Budget :name already covers this cost center for this fiscal year. Cancel and amend it to change the amounts.', ['name' => $other])]);
        }
    }
}
