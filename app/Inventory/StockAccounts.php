<?php

namespace App\Inventory;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * The account a warehouse's stock value is posted to: its own, else the nearest
 * group above it with one, else the company's stock account (as in ERPNext,
 * where each shop's warehouse can carry its own, e.g. "Ranya Stock").
 */
final class StockAccounts
{
    public static function of(Company $company, ?int $warehouseId): ?int
    {
        $seen = [];
        while ($warehouseId && ! isset($seen[$warehouseId])) {
            $seen[$warehouseId] = true;
            $warehouse = DB::table('warehouses')->where('id', $warehouseId)->first(['account_id', 'parent_warehouse_id']);
            if (! $warehouse) {
                break;
            }
            if ($warehouse->account_id) {
                return (int) $warehouse->account_id;
            }
            $warehouseId = $warehouse->parent_warehouse_id ? (int) $warehouse->parent_warehouse_id : null;
        }

        return $company->default_inventory_account_id ? (int) $company->default_inventory_account_id : null;
    }
}
