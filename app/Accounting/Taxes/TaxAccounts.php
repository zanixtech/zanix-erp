<?php

namespace App\Accounting\Taxes;

use App\Models\Account;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared checks for tax rows: an account of the company that is not a group, a rate from 0 to 100, no account twice. */
final class TaxAccounts
{
    public static function check(array $rows, string $table, int $companyId): void
    {
        $errors = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            $n = $i + 1;
            $account = Account::query()->find($row['account_id'] ?? null);
            if (! $account || $account->company_id !== $companyId || $account->is_group) {
                $errors["{$table}.{$i}.account_id"] = __('Row :n: choose an account of this company that is not a group.', ['n' => $n]);
            } elseif (isset($seen[$account->id])) {
                $errors["{$table}.{$i}.account_id"] = __('Row :n: :account is already in row :first.', ['n' => $n, 'account' => $account->label(), 'first' => $seen[$account->id]]);
            } else {
                $seen[$account->id] = $n;
            }
            if (! Decimal::is($row['rate'] ?? null) || bccomp((string) $row['rate'], '0', 9) < 0 || bccomp((string) $row['rate'], '100', 9) > 0) {
                $errors["{$table}.{$i}.rate"] = __('Row :n: the rate is a percentage from 0 to 100.', ['n' => $n]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** An item or item group has at most one item tax template per company. */
    public static function checkItemTaxes(array $rows): array
    {
        $companies = DB::table('item_tax_templates')->whereIn('id', array_filter(array_column($rows, 'item_tax_template_id')))->pluck('company_id', 'id');
        $seen = [];
        foreach ($rows as $i => $row) {
            $company = $companies[$row['item_tax_template_id'] ?? 0] ?? null;
            if ($company !== null && isset($seen[$company])) {
                return ["taxes.{$i}.item_tax_template_id" => __('Row :n: row :first already gives a template for this company; use one per company.', ['n' => $i + 1, 'first' => $seen[$company]])];
            }
            $seen[$company] = $i + 1;
        }

        return [];
    }
}
