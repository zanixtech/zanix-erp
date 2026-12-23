<?php

namespace App\Selling;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Which accounts a sale uses (spec §6.3, as in ERPNext): a customer's own
 * receivable account for the company, else the company's; and a territory's
 * accounts for the company, from the territory itself or the nearest
 * territory above it that has them. Purchases (Hunar, 2026-12-23): the
 * territory's payable account, else the company's.
 */
final class PartyAccounts
{
    /** The customer's receivable account in this company, else the company's. */
    public static function receivable(Company $company, ?int $customerId): ?int
    {
        $own = $customerId ? DB::table('customer_accounts')->where(['parent_type' => 'customer', 'parent_id' => $customerId, 'company_id' => $company->id])
            ->value('receivable_account_id') : null;

        return $own ? (int) $own : ($company->default_receivable_account_id ? (int) $company->default_receivable_account_id : null);
    }

    /** What a purchase for this territory owes is kept in: the territory's payable account (or the nearest above it with one), else the company's. */
    public static function payable(Company $company, ?int $territoryId): ?int
    {
        $own = self::territory($company->id, $territoryId)?->payable_account_id;

        return $own ? (int) $own : ($company->default_payable_account_id ? (int) $company->default_payable_account_id : null);
    }

    /** The territory's accounts row for this company: its own, or the nearest territory above it with one. */
    public static function territory(int $companyId, ?int $territoryId): ?object
    {
        foreach (Territories::withParents($territoryId) as $id) {
            $row = DB::table('territory_accounts')->where(['parent_type' => 'territory', 'parent_id' => $id, 'company_id' => $companyId])->first();
            if ($row) {
                return $row;
            }
        }

        return null;
    }
}
