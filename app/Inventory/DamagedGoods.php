<?php

namespace App\Inventory;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Where goods that came back damaged are kept (Aga, 2027-01-02): one warehouse per company, made the first time it is
 * needed. Nothing is sold from it; a stock entry moves goods out of it or writes them off.
 */
final class DamagedGoods
{
    public static function warehouse(Company $company): int
    {
        DB::table('companies')->where('id', $company->id)->lockForUpdate()->value('id'); // two returns at once make one warehouse
        if ($id = self::find($company->id)) {
            return $id;
        }
        $name = $base = __('Damaged Goods').' - '.$company->abbreviation;
        for ($n = 2; DB::table('warehouses')->where('company_id', $company->id)->whereRaw('lower(warehouse_name) = ?', [mb_strtolower($name)])->exists(); $n++) {
            $name = $base.' '.$n;
        }

        return (int) DB::table('warehouses')->insertGetId(['warehouse_name' => $name, 'company_id' => $company->id, 'is_group' => false, 'is_transit' => false, 'is_damaged' => true, 'is_enabled' => true,
            'parent_warehouse_id' => DB::table('warehouses')->where(['company_id' => $company->id, 'is_group' => true])->whereNull('parent_warehouse_id')->orderBy('id')->value('id'),
            'created_at' => now(), 'updated_at' => now()]);
    }

    public static function notForSale(int $n, object $warehouse): string
    {
        return __('Row :n: :warehouse keeps damaged goods, so nothing is sold from it. Choose another warehouse.', ['n' => $n, 'warehouse' => $warehouse->warehouse_name]);
    }

    public static function find(int $companyId): ?int
    {
        $id = DB::table('warehouses')->where(['company_id' => $companyId, 'is_damaged' => true, 'is_group' => false, 'is_enabled' => true])->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }
}
