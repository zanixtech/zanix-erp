<?php

namespace Tests\Feature\ErpNext;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * A small ERPNext 15 database in SQLite, shaped like the real tables (`tabItem`,
 * `tabAccount`…, the columns the importer reads), so the tests don't need MariaDB.
 */
final class ErpNextFixture
{
    public const CONNECTION = 'erpnext_fixture';

    public static function make(): Connection
    {
        config(['database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(self::CONNECTION);
        $db = DB::connection(self::CONNECTION);

        $tables = [
            'Installed Application' => ['app_name', 'app_version'],
            'Singles' => ['doctype', 'field', 'value'],
            'Company' => ['name', 'company_name', 'abbr', 'default_currency', 'tax_id', 'default_receivable_account', 'default_payable_account', 'default_inventory_account',
                'stock_adjustment_account', 'default_expense_account', 'default_income_account', 'exchange_gain_loss_account', 'stock_received_but_not_billed', 'cost_center'],
            'Account' => ['name', 'account_name', 'account_number', 'parent_account', 'root_type', 'account_type', 'is_group', 'account_currency', 'disabled', 'company', 'lft'],
            'Cost Center' => ['name', 'cost_center_name', 'parent_cost_center', 'is_group', 'disabled', 'company', 'lft'],
            'Fiscal Year' => ['name', 'year', 'year_start_date', 'year_end_date'],
            'Fiscal Year Company' => ['parent', 'company'],
            'UOM' => ['name', 'must_be_whole_number'],
            'UOM Conversion Detail' => ['parent', 'parenttype', 'uom', 'conversion_factor', 'idx'],
            'Item Group' => ['name', 'parent_item_group', 'is_group', 'lft'],
            'Customer Group' => ['name', 'parent_customer_group', 'is_group', 'lft'],
            'Supplier Group' => ['name', 'parent_supplier_group', 'is_group', 'lft'],
            'Warehouse' => ['name', 'parent_warehouse', 'is_group', 'company', 'disabled', 'warehouse_type', 'lft'],
            'Price List' => ['name', 'currency', 'selling', 'buying', 'enabled', 'creation'],
            'Brand' => ['name'],
            'Mode of Payment' => ['name', 'enabled', 'creation'],
            'Mode of Payment Account' => ['parent', 'company', 'default_account'],
            'Sales Person' => ['name', 'sales_person_name', 'is_group', 'enabled', 'commission_rate', 'lft'],
            'Item' => ['name', 'item_name', 'item_group', 'brand', 'stock_uom', 'is_stock_item', 'valuation_method', 'has_variants', 'variant_of', 'has_batch_no', 'has_serial_no',
                'disabled', 'description', 'creation'],
            'Item Barcode' => ['parent', 'parenttype', 'barcode', 'barcode_type', 'idx'],
            'Item Price' => ['name', 'item_code', 'price_list', 'price_list_rate', 'uom', 'valid_from', 'customer', 'supplier', 'batch_no', 'creation'],
            'Customer' => ['name', 'customer_name', 'customer_group', 'customer_type', 'tax_id', 'mobile_no', 'email_id', 'primary_address', 'default_price_list', 'disabled', 'creation'],
            'Supplier' => ['name', 'supplier_name', 'supplier_group', 'supplier_type', 'tax_id', 'mobile_no', 'email_id', 'primary_address', 'default_price_list', 'default_currency', 'disabled', 'creation'],
            'Batch' => ['name', 'batch_id', 'item', 'manufacturing_date', 'expiry_date', 'disabled', 'creation'],
            'Address' => ['name', 'address_line1', 'address_line2', 'city', 'state', 'phone', 'email_id', 'is_primary_address'],
            'Dynamic Link' => ['parent', 'parenttype', 'link_doctype', 'link_name'],
        ];
        foreach ($tables as $table => $columns) {
            $db->getSchemaBuilder()->create('tab'.$table, function ($t) use ($columns) {
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
            });
        }

        $rows = [
            'Installed Application' => [['frappe', '15.108.0'], ['erpnext', '15.108.3']],
            'Singles' => [['Stock Settings', 'valuation_method', 'Moving Average'], ['Stock Settings', 'allow_negative_stock', '0'], ['Selling Settings', 'customer_group', 'Retail']],
            'Company' => [['Sofia', 'Sofia', 'S', 'IQD', '300-1', 'Debtors - S', 'Creditors - S', 'Stock In Hand - S', 'Stock Adjustment - S', 'Cost of Goods Sold - S', 'Sales - S',
                'Exchange Gain/Loss - S', 'Stock Received But Not Billed - S', 'Main - S']],
            'Account' => [
                ['Assets - S', 'Assets', null, null, 'Asset', null, 1, 'IQD', 0, 'Sofia', 1],
                ['Debtors - S', 'Debtors', null, 'Assets - S', 'Asset', 'Receivable', 0, 'IQD', 0, 'Sofia', 2],
                ['Cash - S', 'Cash', '1110', 'Assets - S', 'Asset', 'Cash', 0, 'IQD', 0, 'Sofia', 3],
                ['Cash USD - S', 'Cash USD', null, 'Assets - S', 'Asset', 'Cash', 0, 'USD', 0, 'Sofia', 4],
                ['Stock In Hand - S', 'Stock In Hand', null, 'Assets - S', 'Asset', 'Stock', 0, 'IQD', 0, 'Sofia', 5],
                ['Temporary Opening - S', 'Temporary Opening', null, 'Assets - S', 'Asset', 'Temporary', 0, 'IQD', 0, 'Sofia', 6],
                ['Liabilities - S', 'Liabilities', null, null, 'Liability', null, 1, 'IQD', 0, 'Sofia', 7],
                ['Creditors - S', 'Creditors', null, 'Liabilities - S', 'Liability', 'Payable', 0, 'IQD', 0, 'Sofia', 8],
                ['Stock Received But Not Billed - S', 'Stock Received But Not Billed', null, 'Liabilities - S', 'Liability', 'Stock Received But Not Billed', 0, 'IQD', 0, 'Sofia', 9],
                ['Equity - S', 'Equity', null, null, 'Equity', null, 1, 'IQD', 0, 'Sofia', 10],
                ['Retained Earnings - S', 'Retained Earnings', null, 'Equity - S', 'Equity', 'Equity', 0, 'IQD', 0, 'Sofia', 11],
                ['Income - S', 'Income', null, null, 'Income', null, 1, 'IQD', 0, 'Sofia', 12],
                ['Sales - S', 'Sales', null, 'Income - S', 'Income', 'Direct Income', 0, 'IQD', 0, 'Sofia', 13],
                ['Expenses - S', 'Expenses', null, null, 'Expense', null, 1, 'IQD', 0, 'Sofia', 14],
                ['Cost of Goods Sold - S', 'Cost of Goods Sold', null, 'Expenses - S', 'Expense', 'Cost of Goods Sold', 0, 'IQD', 0, 'Sofia', 15],
                ['Stock Adjustment - S', 'Stock Adjustment', null, 'Expenses - S', 'Expense', 'Stock Adjustment', 0, 'IQD', 0, 'Sofia', 16],
                ['Exchange Gain/Loss - S', 'Exchange Gain/Loss', null, 'Expenses - S', 'Expense', null, 0, 'IQD', 0, 'Sofia', 17],
                ['Round Off - S', 'Round Off', null, 'Expenses - S', 'Expense', 'Round Off', 0, 'IQD', 1, 'Sofia', 18],
            ],
            'Cost Center' => [['Sofia - S', 'Sofia', null, 1, 0, 'Sofia', 1], ['Main - S', 'Main', 'Sofia - S', 0, 0, 'Sofia', 2]],
            'Fiscal Year' => [['2025', '2025', '2025-01-01', '2025-12-31'], ['2026', '2026', '2026-01-01', '2026-12-31'], ['Other 2026', 'Other 2026', '2026-01-01', '2026-12-31']],
            'Fiscal Year Company' => [['Other 2026', 'Another Company']],
            'UOM' => [['Nos', 1], ['Box', 1], ['Litre', 0]],
            'UOM Conversion Detail' => [['MILK', 'Item', 'Nos', '1.000000000', 1], ['MILK', 'Item', 'Box', '12.000000000', 2]],
            'Item Group' => [['All Item Groups', null, 1, 1], ['Baby Milk', 'All Item Groups', 0, 2], ['Products', 'All Item Groups', 0, 3]],
            'Customer Group' => [['All Customer Groups', null, 1, 1], ['Retail', 'All Customer Groups', 0, 2]],
            'Supplier Group' => [['All Supplier Groups', null, 1, 1], ['Distributor', 'All Supplier Groups', 0, 2]],
            'Warehouse' => [['All Warehouses - S', null, 1, 'Sofia', 0, null, 1], ['Sofia Center - S', 'All Warehouses - S', 0, 'Sofia', 0, null, 2],
                ['Goods In Transit - S', 'All Warehouses - S', 0, 'Sofia', 0, 'Transit', 3]],
            'Price List' => [['Standard Selling', 'IQD', 1, 0, 1, '2025-01-01'], ['Standard Buying', 'IQD', 0, 1, 1, '2025-01-02']],
            'Brand' => [['Nutri']],
            'Mode of Payment' => [['Cash', 1, '2025-01-01'], ['Cheque', 1, '2025-01-02']],
            'Mode of Payment Account' => [['Cash', 'Sofia', 'Cash - S']],
            'Sales Person' => [['Sales Team', 'Sales Team', 1, 1, null, 1], ['Rebin', 'Rebin', 0, 1, '2.5', 2]],
            'Item' => [
                ['MILK', 'Aptamil 1', 'Baby Milk', 'Nutri', 'Nos', 1, null, 0, null, 1, 0, 0, '<div><p>Aptamil 1</p></div>', '2025-01-01'],
                ['DIAPER', 'Molfix 4', 'Products', null, 'Nos', 1, 'FIFO', 0, null, 0, 0, 0, '<p>128 pieces<br>size 4</p>', '2025-01-02'],
                ['WRAP', 'Gift wrap', 'Products', null, 'Nos', 0, null, 0, null, 0, 0, 1, null, '2025-01-03'],
            ],
            'Item Barcode' => [['MILK', 'Item', '8690000000017', 'EAN', 1], ['DIAPER', 'Item', '8690000000017', 'EAN', 1], ['DIAPER', 'Item', '8690000000024', 'EAN-13', 2]],
            'Item Price' => [
                ['p1', 'MILK', 'Standard Selling', '15000.000000000', 'Nos', '2025-01-01', null, null, null, '2025-01-01'],
                ['p2', 'MILK', 'Standard Selling', '170000.500000000', 'Box', '2025-01-01', null, null, null, '2025-01-02'],
                ['p3', 'MILK', 'Standard Buying', '11000.000000000', 'Nos', null, null, 'SUP-0001', null, '2025-01-03'],
            ],
            'Customer' => [
                ['CUST-0001', 'Local Customer', null, 'Company', null, null, null, null, null, 0, '2025-01-01'],
                ['CUST-0002', 'کۆمپانیای البیلاد', 'Retail', 'Individual', '400-2', '0750 111 2233', 'not-an-email', 'Gulan St.<br>Erbil<br>', 'Standard Selling', 0, '2025-01-02'],
            ],
            'Supplier' => [['SUP-0001', 'Nutri Holland', 'Distributor', 'Company', null, '0770 000 0000', 'sales@nutri.example', null, 'Standard Buying', 'USD', 0, '2025-01-01']],
            'Batch' => [['B-001', 'B-001', 'MILK', '2025-01-01', '2026-06-30', 0, '2025-01-05'], ['OLD-1', 'OLD-1', 'DIAPER', null, '2025-03-01', 0, '2025-01-06']],
            'Address' => [['CUST-0001-Billing', '60m Street', null, 'Erbil', null, '0750 999 8877', 'shop@local.example', 1]],
            'Dynamic Link' => [['CUST-0001-Billing', 'Address', 'Customer', 'CUST-0001']],
        ];
        foreach ($rows as $table => $list) {
            $columns = $tables[$table];
            $db->table('tab'.$table)->insert(array_map(fn (array $row) => array_combine($columns, $row), $list));
        }

        return $db;
    }
}
