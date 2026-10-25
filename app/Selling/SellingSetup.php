<?php

namespace App\Selling;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/** Customer and supplier groups, and standard price lists in the company's currency (safe to run again). */
class SellingSetup
{
    public function forCompany(Company $company): void
    {
        $now = now();
        foreach (['customer_groups' => ['customer_group_name', 'parent_customer_group_id', __('All Customer Groups'), [__('Individual'), __('Commercial')]],
            'supplier_groups' => ['supplier_group_name', 'parent_supplier_group_id', __('All Supplier Groups'), [__('Local'), __('Foreign')]]] as $table => [$name, $parent, $root, $children]) {
            if (! DB::table($table)->exists()) {
                $rootId = DB::table($table)->insertGetId([$name => $root, 'is_group' => true, 'created_at' => $now, 'updated_at' => $now]);
                foreach ($children as $child) {
                    DB::table($table)->insert([$name => $child, $parent => $rootId, 'is_group' => false, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }

        foreach ([[__('Standard Selling'), true, false], [__('Standard Buying'), false, true]] as [$list, $selling, $buying]) {
            if (! DB::table('price_lists')->where(['selling' => $selling, 'buying' => $buying])->exists() && $company->default_currency_id) {
                DB::table('price_lists')->insertOrIgnore(['price_list_name' => $list, 'currency_id' => $company->default_currency_id, 'selling' => $selling, 'buying' => $buying,
                    'is_enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
}
