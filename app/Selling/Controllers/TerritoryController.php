<?php

namespace App\Selling\Controllers;

use App\Accounting\AccountUse;
use App\Inventory\DamagedGoods;
use App\Inventory\TreeRules;
use App\Metadata\DocumentController;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Territories: a tree, e.g. All Territories › Erbil › Erbil Zone 1. */
class TerritoryController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        TreeRules::check('territories', 'parent_territory_id', $data, $existing?->getKey(), __('territory'));

        // Each account and warehouse must belong to the row's company, and not be a group.
        $errors = [];
        $seen = [];
        foreach ($data['accounts'] ?? [] as $i => $row) {
            $n = $i + 1;
            $company = (int) ($row['company_id'] ?? 0);
            if (isset($seen[$company])) {
                $errors["accounts.{$i}.company_id"] = __('Row :n: this company already has a row (:first).', ['n' => $n, 'first' => $seen[$company]]);
            }
            $seen[$company] = $n;
            foreach (['receivable_account_id', 'income_account_id', 'cogs_account_id', 'discount_account_id'] as $field) {
                $account = filled($row[$field] ?? null) ? DB::table('accounts')->find($row[$field]) : null;
                if ($account && ((int) $account->company_id !== $company || $account->is_group)) {
                    $errors["accounts.{$i}.{$field}"] = __('Row :n: choose an account of that company that isn\'t a group.', ['n' => $n]);
                } elseif ($account && AccountUse::isForeign((int) $account->id)
                    && ! ($existing && DB::table('territory_accounts')->where(['parent_type' => 'territory', 'parent_id' => $existing->getKey(), $field => $account->id])->exists())) {
                    $errors["accounts.{$i}.{$field}"] = __('Row :n: this account is kept in another currency. Choose one in the company\'s currency: invoices in any currency are posted to it at their exchange rate.', ['n' => $n]);
                }
            }
            $warehouse = filled($row['warehouse_id'] ?? null) ? DB::table('warehouses')->find($row['warehouse_id']) : null;
            if ($warehouse && ((int) $warehouse->company_id !== $company || $warehouse->is_group)) {
                $errors["accounts.{$i}.warehouse_id"] = __('Row :n: choose a warehouse of that company that isn\'t a group.', ['n' => $n]);
            } elseif ($warehouse?->is_damaged) {
                $errors["accounts.{$i}.warehouse_id"] = DamagedGoods::notForSale($n, $warehouse);
            }
            $method = filled($row['payment_method_id'] ?? null) ? DB::table('payment_methods')->find($row['payment_method_id']) : null;
            if ($method && (int) $method->company_id !== $company) {
                $errors["accounts.{$i}.payment_method_id"] = __('Row :n: choose a payment method of that company.', ['n' => $n]);
            }
            if (Decimal::is($row['discount_percentage'] ?? null) && (bccomp((string) $row['discount_percentage'], '0', 9) < 0 || bccomp((string) $row['discount_percentage'], '100', 9) > 0)) {
                $errors["accounts.{$i}.discount_percentage"] = __('Row :n: the discount is a percentage from 0 to 100.', ['n' => $n]);
            }
            if (Decimal::is($row['discount_percentage'] ?? null) && bccomp((string) $row['discount_percentage'], '0', 9) > 0 && Decimal::is($row['discount_amount'] ?? null) && bccomp((string) $row['discount_amount'], '0', 3) > 0) {
                $errors["accounts.{$i}.discount_amount"] = __('Row :n: give either a discount % or an amount, not both.', ['n' => $n]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
