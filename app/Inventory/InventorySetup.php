<?php

namespace App\Inventory;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * What a company starts with in Stock (spec §6.2): common units, item groups
 * and its warehouses, including one for goods in transit. Safe to run again.
 */
class InventorySetup
{
    /** name => whole numbers only */
    private const UNITS = ['Piece' => true, 'Box' => true, 'Carton' => true, 'Dozen' => true, 'Pair' => true, 'Set' => true,
        'Kg' => false, 'Gram' => false, 'Litre' => false, 'Metre' => false, 'Hour' => false];

    public function forCompany(Company $company): void
    {
        $now = now();

        foreach (self::UNITS as $unit => $whole) {
            if (! DB::table('uoms')->whereRaw('lower(uom_name) = ?', [mb_strtolower($unit)])->exists()) {
                DB::table('uoms')->insert(['uom_name' => $unit, 'must_be_whole_number' => $whole, 'is_enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        if (! DB::table('item_groups')->exists()) {
            $root = DB::table('item_groups')->insertGetId(['item_group_name' => __('All Item Groups'), 'is_group' => true, 'created_at' => $now, 'updated_at' => $now]);
            foreach ([__('Products'), __('Services'), __('Raw Materials')] as $group) {
                DB::table('item_groups')->insert(['item_group_name' => $group, 'parent_item_group_id' => $root, 'is_group' => false, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        foreach (['stock_entry' => 'MAT-STE-.YYYY.-.#####', 'stock_reconciliation' => 'MAT-RECO-.YYYY.-.#####', 'landed_cost_voucher' => 'MAT-LCV-.YYYY.-.#####'] as $docType => $pattern) {
            if ($typeId = DB::table('doc_types')->where('name', $docType)->value('id')) {
                DB::table('naming_series')->where(['doc_type_id' => $typeId, 'pattern' => $pattern])->exists()
                    || DB::table('naming_series')->insert(['doc_type_id' => $typeId, 'company_id' => null, 'pattern' => $pattern, 'is_default' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        if (! DB::table('warehouses')->where('company_id', $company->id)->exists()) {
            $suffix = ' - '.$company->abbreviation;
            $root = DB::table('warehouses')->insertGetId(['warehouse_name' => __('All Warehouses').$suffix, 'company_id' => $company->id, 'is_group' => true, 'is_enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            foreach ([[__('Main Store').$suffix, false], [__('Goods In Transit').$suffix, true]] as [$name, $transit]) {
                DB::table('warehouses')->insert(['warehouse_name' => $name, 'company_id' => $company->id, 'parent_warehouse_id' => $root, 'is_group' => false,
                    'is_transit' => $transit, 'is_enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
}
