<?php

namespace App\Accounting;

use App\Models\Account;
use App\Models\Company;
use App\Printing\Money;
use Illuminate\Support\Facades\DB;

/**
 * The chart of accounts with balances, for the tree and tile views. Two
 * queries in total: the accounts, and ledger sums per account; group
 * balances are rolled up here. Balances show the natural way round: debit
 * accounts (assets, expenses) as debits, the others as credits.
 */
class ChartTree
{
    /** @return list<array<string, mixed>> */
    public function nodes(Company $company): array
    {
        $digits = $company->defaultCurrency?->fraction_digits ?? 0;
        $accounts = Account::query()->where('company_id', $company->id)
            ->get(['id', 'parent_account_id', 'account_number', 'account_name', 'root_type', 'account_type', 'is_group', 'is_enabled']);

        $net = DB::table('gl_entries')->where('company_id', $company->id)->where('is_cancelled', false)
            ->groupBy('account_id')->selectRaw('account_id, sum(debit) - sum(credit) as net')->pluck('net', 'account_id')
            ->map(fn ($v) => (string) $v)->all();

        // Roll each account's net up through its ancestors.
        $parent = $accounts->pluck('parent_account_id', 'id')->all();
        $total = [];
        foreach ($net as $id => $amount) {
            for ($node = (int) $id, $guard = 0; $node && $guard < 20; $node = (int) ($parent[$node] ?? 0), $guard++) {
                $total[$node] = bcadd($total[$node] ?? '0', $amount, 3);
            }
        }

        return $accounts
            ->sort(fn (Account $a, Account $b) => strnatcmp((string) $a->account_number, (string) $b->account_number) ?: strcmp($a->account_name, $b->account_name))
            ->map(function (Account $a) use ($total, $digits) {
                $balance = $total[$a->id] ?? '0';
                $natural = AccountTypes::isDebitNormal($a->root_type) ? $balance : bcmul($balance, '-1', 3);

                return [
                    'id' => $a->id,
                    'parent' => $a->parent_account_id,
                    'number' => $a->account_number,
                    'name' => $a->displayName(),
                    'root' => $a->root_type,
                    'type' => $a->account_type,
                    'group' => $a->is_group,
                    'enabled' => $a->is_enabled,
                    'balance' => bccomp($natural, '0', 3) === 0 ? '' : Money::format($natural, $digits),
                    'negative' => bccomp($natural, '0', 3) < 0,
                ];
            })->values()->all();
    }
}
