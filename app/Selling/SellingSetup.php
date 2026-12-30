<?php

namespace App\Selling;

use App\Accounting\ChartOfAccounts;
use App\Models\Company;
use Illuminate\Support\Facades\DB;

/** Customer and supplier groups, the territory tree's root, and standard price lists in the company's currency (safe to run again). */
class SellingSetup
{
    public function forCompany(Company $company): void
    {
        $now = now();
        foreach (['customer_groups' => ['customer_group_name', 'parent_customer_group_id', __('All Customer Groups'), [__('Individual'), __('Commercial')]],
            'supplier_groups' => ['supplier_group_name', 'parent_supplier_group_id', __('All Supplier Groups'), [__('Local'), __('Foreign')]],
            'territories' => ['territory_name', 'parent_territory_id', __('All Territories'), []]] as $table => [$name, $parent, $root, $children]) {
            if (! DB::table($table)->exists()) {
                $rootId = DB::table($table)->insertGetId([$name => $root, 'is_group' => true, 'created_at' => $now, 'updated_at' => $now]);
                foreach ($children as $child) {
                    DB::table($table)->insert([$name => $child, $parent => $rootId, 'is_group' => false, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }

        // A Cash payment method on the chart's cash account, to start with.
        if (! DB::table('payment_methods')->where('company_id', $company->id)->exists() && ($cash = ChartOfAccounts::role($company, 'cash'))) {
            DB::table('payment_methods')->insert(['company_id' => $company->id, 'method_name' => __('Cash'), 'account_id' => $cash->id, 'is_enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (['sales_invoice' => 'ACC-SINV-.YYYY.-.#####', 'purchase_invoice' => 'ACC-PINV-.YYYY.-.#####', 'payment_entry' => 'ACC-PAY-.YYYY.-.#####',
            'quotation' => 'SAL-QTN-.YYYY.-.#####', 'sales_order' => 'SAL-ORD-.YYYY.-.#####', 'delivery_note' => 'MAT-DN-.YYYY.-.#####',
            'purchase_request' => 'PUR-REQ-.YYYY.-.#####', 'purchase_order' => 'PUR-ORD-.YYYY.-.#####', 'purchase_receipt' => 'MAT-PRE-.YYYY.-.#####',
            'sales_return' => 'ACC-SRET-.YYYY.-.#####', 'purchase_return' => 'ACC-PRET-.YYYY.-.#####', 'bank_statement' => 'ACC-BST-.YYYY.-.#####', 'petty_cash_voucher' => 'ACC-PCV-.YYYY.-.#####', 'invoice_discount' => 'ACC-DISC-.YYYY.-.#####', 'customer_visit' => 'SAL-VISIT-.YYYY.-.#####', 'customer_adjustment' => 'ACC-CADJ-.YYYY.-.#####', 'customer_balance_transfer' => 'ACC-CBT-.YYYY.-.#####', 'asset' => 'ACC-ASSET-.YYYY.-.#####', 'pos_shift' => 'POS-SHIFT-.YYYY.-.#####', 'lead' => 'CRM-LEAD-.YYYY.-.#####'] as $docType => $pattern) {
            if ($typeId = DB::table('doc_types')->where('name', $docType)->value('id')) {
                DB::table('naming_series')->where(['doc_type_id' => $typeId, 'pattern' => $pattern])->exists()
                    || DB::table('naming_series')->insert(['doc_type_id' => $typeId, 'company_id' => null, 'pattern' => $pattern, 'is_default' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // Customers and suppliers are numbered CUST-0001, SUP-0001 ... when their ID is left empty (Hunar, 2026-12-16).
        // Only where the doc type has no numbering yet, so one a company set up itself is kept.
        foreach (['customer' => 'CUST-.####', 'supplier' => 'SUP-.####'] as $party => $pattern) {
            if (($typeId = DB::table('doc_types')->where('name', $party)->value('id')) && ! DB::table('naming_series')->where('doc_type_id', $typeId)->exists()) {
                DB::table('naming_series')->insert(['doc_type_id' => $typeId, 'company_id' => null, 'pattern' => $pattern, 'is_default' => true, 'created_at' => $now, 'updated_at' => $now]);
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
