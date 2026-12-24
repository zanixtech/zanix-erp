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
            'Territory' => ['name', 'parent_territory', 'is_group', 'lft'],
            'Party Account' => ['parent', 'parenttype', 'company', 'account'],
            'Territories Account' => ['name', 'territory', 'deboers', 'income_accounts', 'express_accounts', 'discount_accounts', 'discount_percentage', 'discount_amount', 'cash__bank_account', 'warehouse'],
            'Warehouse' => ['name', 'parent_warehouse', 'is_group', 'company', 'disabled', 'warehouse_type', 'lft', 'account'],
            'Price List' => ['name', 'currency', 'selling', 'buying', 'enabled', 'creation'],
            'Brand' => ['name'],
            'Mode of Payment' => ['name', 'enabled', 'creation'],
            'Mode of Payment Account' => ['parent', 'company', 'default_account'],
            'Sales Person' => ['name', 'sales_person_name', 'is_group', 'enabled', 'commission_rate', 'lft'],
            'Sales Team' => ['parent', 'parenttype', 'sales_person', 'allocated_percentage', 'idx'],
            'Item' => ['name', 'item_name', 'item_group', 'brand', 'stock_uom', 'is_stock_item', 'valuation_method', 'has_variants', 'variant_of', 'has_batch_no', 'has_serial_no',
                'disabled', 'description', 'creation'],
            'Item Barcode' => ['parent', 'parenttype', 'barcode', 'barcode_type', 'idx'],
            'Item Price' => ['name', 'item_code', 'price_list', 'price_list_rate', 'uom', 'valid_from', 'customer', 'supplier', 'batch_no', 'creation'],
            'Customer' => ['name', 'customer_name', 'customer_group', 'customer_type', 'tax_id', 'mobile_no', 'email_id', 'primary_address', 'default_price_list', 'disabled', 'creation', 'territory'],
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
            'Territory' => [['All Territories', null, 1, 1], ['Erbil', 'All Territories', 1, 2], ['Erbil Zone 1', 'Erbil', 0, 3]],
            'Party Account' => [['CUST-0002', 'Customer', 'Sofia', 'Debtors - S'], ['CUST-0002', 'Customer', 'Another Co', 'Debtors - A']],
            'Territories Account' => [['1', 'Erbil', 'Debtors - S', 'Sales - S', 'Cost of Goods Sold - S', null, '5', '0', 'Cash - S', 'Sofia Center - S']],
            'Warehouse' => [['All Warehouses - S', null, 1, 'Sofia', 0, null, 1, null], ['Sofia Center - S', 'All Warehouses - S', 0, 'Sofia', 0, null, 2, 'Stock In Hand - S'],
                ['Goods In Transit - S', 'All Warehouses - S', 0, 'Sofia', 0, 'Transit', 3, null]],
            'Price List' => [['Standard Selling', 'IQD', 1, 0, 1, '2025-01-01'], ['Standard Buying', 'IQD', 0, 1, 1, '2025-01-02']],
            'Brand' => [['Nutri']],
            'Mode of Payment' => [['Cash', 1, '2025-01-01'], ['Cheque', 1, '2025-01-02']],
            'Mode of Payment Account' => [['Cash', 'Sofia', 'Cash - S']],
            'Sales Person' => [['Sales Team', 'Sales Team', 1, 1, null, 1], ['Rebin', 'Rebin', 0, 1, '2.5', 2]],
            'Sales Team' => [['CUST-0002', 'Customer', 'Rebin', '100', 1], ['ACC-SINV-2025-00005', 'Sales Invoice', 'Rebin', '100', 1]],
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
                ['CUST-0001', 'Local Customer', null, 'Company', null, null, null, null, null, 0, '2025-01-01', null],
                ['CUST-0002', 'کۆمپانیای البیلاد', 'Retail', 'Individual', '400-2', '0750 111 2233', 'not-an-email', 'Gulan St.<br>Erbil<br>', 'Standard Selling', 0, '2025-01-02', 'Erbil Zone 1'],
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

    /** A small but complete history on top of make(): every kind of document, with ERPNext's own accounting and stock entries. */
    public static function withHistory(): Connection
    {
        $db = DB::connection(self::CONNECTION);
        $db->table('tabAccount')->insert(['name' => 'Cash - Qaladiza - S', 'account_name' => 'Cash - Qaladiza', 'parent_account' => 'Assets - S', 'root_type' => 'Asset',
            'account_type' => 'Cash', 'is_group' => 0, 'account_currency' => 'IQD', 'disabled' => 0, 'company' => 'Sofia', 'lft' => 3.5]);

        $doc = ['company', 'docstatus', 'creation', 'modified', 'remarks'];
        $tables = [
            'Sales Invoice' => [...$doc, 'name', 'customer', 'posting_date', 'due_date', 'currency', 'conversion_rate', 'selling_price_list', 'update_stock', 'set_warehouse', 'cost_center',
                'total_qty', 'total', 'net_total', 'total_taxes_and_charges', 'grand_total', 'rounded_total', 'base_grand_total', 'base_rounded_total', 'disable_rounded_total',
                'outstanding_amount', 'is_return', 'return_against', 'is_pos', 'paid_amount', 'territory', 'debit_to'],
            'Purchase Invoice' => [...$doc, 'name', 'supplier', 'posting_date', 'due_date', 'bill_no', 'bill_date', 'currency', 'conversion_rate', 'buying_price_list', 'update_stock',
                'set_warehouse', 'cost_center', 'total_qty', 'total', 'net_total', 'total_taxes_and_charges', 'grand_total', 'rounded_total', 'base_grand_total', 'base_rounded_total',
                'disable_rounded_total', 'outstanding_amount', 'is_return', 'return_against'],
            'Sales Invoice Item' => ['parent', 'idx', 'item_code', 'item_name', 'qty', 'uom', 'conversion_factor', 'stock_qty', 'price_list_rate', 'discount_percentage', 'rate', 'amount',
                'net_amount', 'income_account', 'warehouse', 'cost_center'],
            'Purchase Invoice Item' => ['parent', 'idx', 'item_code', 'item_name', 'qty', 'uom', 'conversion_factor', 'stock_qty', 'price_list_rate', 'discount_percentage', 'rate', 'amount',
                'net_amount', 'expense_account', 'warehouse', 'cost_center'],
            'Sales Taxes and Charges' => ['parent', 'idx', 'account_head', 'rate', 'description', 'included_in_print_rate', 'tax_amount'],
            'Purchase Taxes and Charges' => ['parent', 'idx', 'account_head', 'rate', 'description', 'included_in_print_rate', 'tax_amount'],
            'Payment Schedule' => ['parent', 'idx', 'due_date', 'invoice_portion', 'payment_amount', 'outstanding'],
            'Payment Entry' => [...$doc, 'name', 'payment_type', 'party_type', 'party', 'posting_date', 'paid_from', 'paid_to', 'paid_amount', 'received_amount', 'base_paid_amount',
                'base_received_amount', 'paid_from_account_currency', 'paid_to_account_currency', 'source_exchange_rate', 'target_exchange_rate', 'mode_of_payment', 'reference_no',
                'reference_date', 'total_allocated_amount', 'unallocated_amount', 'difference_amount'],
            'Payment Entry Reference' => ['parent', 'idx', 'reference_doctype', 'reference_name', 'allocated_amount', 'outstanding_amount', 'exchange_rate'],
            'Journal Entry' => [...$doc, 'name', 'posting_date', 'voucher_type', 'title', 'total_debit', 'total_credit', 'user_remark'],
            'Journal Entry Account' => ['parent', 'idx', 'account', 'cost_center', 'debit_in_account_currency', 'credit_in_account_currency', 'exchange_rate', 'debit', 'credit', 'user_remark'],
            'Stock Entry' => [...$doc, 'name', 'purpose', 'stock_entry_type', 'posting_date', 'from_warehouse', 'to_warehouse', 'total_outgoing_value', 'total_incoming_value'],
            'Stock Entry Detail' => ['parent', 'idx', 'item_code', 's_warehouse', 't_warehouse', 'qty', 'uom', 'conversion_factor', 'transfer_qty', 'basic_rate', 'amount', 'expense_account', 'cost_center'],
            'Stock Reconciliation' => [...$doc, 'name', 'purpose', 'posting_date', 'expense_account', 'difference_amount'],
            'Stock Reconciliation Item' => ['parent', 'idx', 'item_code', 'warehouse', 'qty', 'valuation_rate', 'current_qty', 'current_valuation_rate', 'amount_difference'],
            'GL Entry' => ['name', 'company', 'is_cancelled', 'posting_date', 'creation', 'voucher_type', 'voucher_no', 'fiscal_year', 'account', 'cost_center', 'debit', 'credit',
                'account_currency', 'debit_in_account_currency', 'credit_in_account_currency', 'remarks', 'party_type', 'party'],
            'Stock Ledger Entry' => ['name', 'company', 'is_cancelled', 'posting_date', 'posting_time', 'creation', 'modified', 'voucher_type', 'voucher_no', 'item_code', 'warehouse',
                'actual_qty', 'incoming_rate', 'qty_after_transaction', 'valuation_rate', 'stock_value', 'stock_value_difference', 'stock_queue', 'batch_no', 'serial_and_batch_bundle'],
            'Bin' => ['item_code', 'warehouse', 'actual_qty', 'valuation_rate', 'stock_value'],
            'POS Invoice' => ['name', 'company', 'docstatus'],
        ];
        foreach ($tables as $table => $columns) {
            $db->getSchemaBuilder()->create('tab'.$table, function ($t) use ($columns) {
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
            });
        }
        $put = fn (string $table, array $rows) => $db->table('tab'.$table)->insert($rows);
        $stamp = fn (string $date) => ['company' => 'Sofia', 'creation' => $date.' 10:00:00', 'modified' => $date.' 10:00:00'];
        $gl = function (string $voucherType, string $voucher, string $date, array $lines, int $cancelled = 0) use ($put) {
            static $n = 0;
            foreach ($lines as $l) {
                $n++;
                $put('GL Entry', [['name' => 'GL'.$n, 'company' => 'Sofia', 'is_cancelled' => $cancelled, 'posting_date' => $date, 'creation' => $date.' 10:00:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
                    'voucher_type' => $voucherType, 'voucher_no' => $voucher, 'fiscal_year' => '2025', 'account' => $l[0], 'cost_center' => 'Main - S', 'debit' => $l[1], 'credit' => $l[2],
                    'account_currency' => 'IQD', 'debit_in_account_currency' => $l[1], 'credit_in_account_currency' => $l[2], 'remarks' => null, 'party_type' => $l[3] ?? null, 'party' => $l[4] ?? null]]);
            }
        };
        $sle = function (string $voucherType, string $voucher, string $date, string $warehouse, string $qty, string $after, string $value, string $difference, string $time = '10:00:00') use ($put) {
            static $n = 0;
            $put('Stock Ledger Entry', [['name' => 'SLE'.(++$n), 'company' => 'Sofia', 'is_cancelled' => 0, 'posting_date' => $date, 'posting_time' => $time, 'creation' => $date.' '.$time,
                'modified' => $date.' '.$time, 'voucher_type' => $voucherType, 'voucher_no' => $voucher, 'item_code' => 'MILK', 'warehouse' => $warehouse, 'actual_qty' => $qty,
                'incoming_rate' => '11000', 'qty_after_transaction' => $after, 'valuation_rate' => '11000.000000000', 'stock_value' => $value, 'stock_value_difference' => $difference,
                'stock_queue' => (float) $after > 0 ? '[['.(float) $after.', 11000.0]]' : '[]', 'batch_no' => null, 'serial_and_batch_bundle' => null]]);
        };
        $invoice = ['currency' => 'IQD', 'conversion_rate' => '1', 'update_stock' => 1, 'set_warehouse' => 'Sofia Center - S', 'cost_center' => 'Main - S', 'disable_rounded_total' => 0, 'remarks' => null];

        // A bill for 10 tins, half paid; a cancelled one adds up to nothing.
        $put('Purchase Invoice', [$stamp('2025-02-01') + $invoice + ['name' => 'ACC-PINV-2025-00001', 'docstatus' => 1, 'supplier' => 'SUP-0001', 'posting_date' => '2025-02-01',
            'due_date' => '2025-03-01', 'bill_no' => 'NH-77', 'bill_date' => '2025-01-30', 'buying_price_list' => 'Standard Buying', 'total_qty' => '10.000000000', 'total' => '110000.000000000',
            'net_total' => '110000.000000000', 'total_taxes_and_charges' => '0', 'grand_total' => '110000.000000000', 'rounded_total' => '110000.000000000', 'base_grand_total' => '110000.000000000',
            'base_rounded_total' => '110000.000000000', 'outstanding_amount' => '60000.000000000', 'is_return' => 0, 'return_against' => null],
            $stamp('2025-02-02') + $invoice + ['name' => 'ACC-PINV-2025-00002', 'docstatus' => 2, 'supplier' => 'SUP-0001', 'posting_date' => '2025-02-02', 'due_date' => null, 'bill_no' => null,
                'bill_date' => null, 'buying_price_list' => 'Standard Buying', 'total_qty' => '1', 'total' => '9000', 'net_total' => '9000', 'total_taxes_and_charges' => '0', 'grand_total' => '9000',
                'rounded_total' => '9000', 'base_grand_total' => '9000', 'base_rounded_total' => '9000', 'outstanding_amount' => '0', 'is_return' => 0, 'return_against' => null]]);
        $put('Purchase Invoice Item', [['parent' => 'ACC-PINV-2025-00001', 'idx' => 1, 'item_code' => 'MILK', 'item_name' => 'Aptamil 1', 'qty' => '10', 'uom' => 'Nos', 'conversion_factor' => '1',
            'stock_qty' => '10', 'price_list_rate' => '11000', 'discount_percentage' => '0', 'rate' => '11000.000000000', 'amount' => '110000', 'net_amount' => '110000',
            'expense_account' => 'Stock In Hand - S', 'warehouse' => 'Sofia Center - S', 'cost_center' => 'Main - S']]);
        $gl('Purchase Invoice', 'ACC-PINV-2025-00001', '2025-02-01', [['Stock In Hand - S', '110000', '0'], ['Creditors - S', '0', '110000', 'Supplier', 'SUP-0001']]);
        $gl('Purchase Invoice', 'ACC-PINV-2025-00002', '2025-02-02', [['Stock In Hand - S', '9000', '0'], ['Creditors - S', '0', '9000', 'Supplier', 'SUP-0001'],
            ['Stock In Hand - S', '0', '9000'], ['Creditors - S', '9000', '0', 'Supplier', 'SUP-0001']], cancelled: 1);
        $sle('Purchase Invoice', 'ACC-PINV-2025-00001', '2025-02-01', 'Sofia Center - S', '10', '10', '110000', '110000');

        // A sale of 4 with 10% tax and two instalments; one tin comes back against it.
        $put('Sales Invoice', [
            $stamp('2025-03-01') + $invoice + ['name' => 'ACC-SINV-2025-00005', 'docstatus' => 1, 'customer' => 'CUST-0002', 'posting_date' => '2025-03-01', 'due_date' => '2025-04-01',
                'selling_price_list' => 'Standard Selling', 'total_qty' => '4', 'total' => '60000', 'net_total' => '60000', 'total_taxes_and_charges' => '6000', 'grand_total' => '66000',
                'rounded_total' => '66000', 'base_grand_total' => '66000', 'base_rounded_total' => '66000', 'outstanding_amount' => '26000.000000000', 'is_return' => 0, 'return_against' => null, 'is_pos' => 0, 'paid_amount' => '0'],
            $stamp('2025-03-05') + $invoice + ['name' => 'ACC-SINV-RET-2025-00001', 'docstatus' => 1, 'customer' => 'CUST-0002', 'posting_date' => '2025-03-05', 'due_date' => null,
                'selling_price_list' => 'Standard Selling', 'total_qty' => '-1', 'total' => '-15000', 'net_total' => '-15000', 'total_taxes_and_charges' => '0', 'grand_total' => '-15000',
                'rounded_total' => '-15000', 'base_grand_total' => '-15000', 'base_rounded_total' => '-15000', 'outstanding_amount' => '0', 'is_return' => 1, 'return_against' => 'ACC-SINV-2025-00005', 'is_pos' => 0, 'paid_amount' => '0'],
            $stamp('2025-03-06') + $invoice + ['name' => 'ACC-SINV-RET-2025-00002', 'docstatus' => 1, 'customer' => 'CUST-0001', 'posting_date' => '2025-03-06', 'due_date' => null, 'update_stock' => 0,
                'selling_price_list' => 'Standard Selling', 'total_qty' => '-1', 'total' => '-5000', 'net_total' => '-5000', 'total_taxes_and_charges' => '0', 'grand_total' => '-5000',
                'rounded_total' => '-5000', 'base_grand_total' => '-5000', 'base_rounded_total' => '-5000', 'outstanding_amount' => '0', 'is_return' => 1, 'return_against' => null, 'is_pos' => 1, 'paid_amount' => '-5000'],
            $stamp('2025-03-07') + $invoice + ['name' => 'ACC-SINV-2025-00099', 'docstatus' => 0, 'customer' => 'CUST-0002', 'posting_date' => '2025-03-07', 'due_date' => null,
                'selling_price_list' => 'Standard Selling', 'total_qty' => '1', 'total' => '1', 'net_total' => '1', 'total_taxes_and_charges' => '0', 'grand_total' => '1', 'rounded_total' => '1',
                'base_grand_total' => '1', 'base_rounded_total' => '1', 'outstanding_amount' => '1', 'is_return' => 0, 'return_against' => null, 'is_pos' => 0, 'paid_amount' => '0'],
        ]);
        $db->table('tabSales Invoice')->where('name', 'ACC-SINV-2025-00005')->update(['territory' => 'Erbil Zone 1', 'debit_to' => 'Debtors - S']);
        $line = ['uom' => 'Nos', 'conversion_factor' => '1', 'discount_percentage' => '0', 'income_account' => 'Sales - S', 'warehouse' => 'Sofia Center - S', 'cost_center' => 'Main - S'];
        $put('Sales Invoice Item', [
            $line + ['parent' => 'ACC-SINV-2025-00005', 'idx' => 1, 'item_code' => 'MILK', 'item_name' => 'Aptamil 1', 'qty' => '4', 'stock_qty' => '4', 'price_list_rate' => '15000', 'rate' => '15000', 'amount' => '60000', 'net_amount' => '60000'],
            $line + ['parent' => 'ACC-SINV-RET-2025-00001', 'idx' => 1, 'item_code' => 'MILK', 'item_name' => 'Aptamil 1', 'qty' => '-1', 'stock_qty' => '-1', 'price_list_rate' => '15000', 'rate' => '15000', 'amount' => '-15000', 'net_amount' => '-15000'],
            $line + ['parent' => 'ACC-SINV-RET-2025-00002', 'idx' => 1, 'item_code' => 'DIAPER', 'item_name' => 'Molfix 4', 'qty' => '-1', 'stock_qty' => '-1', 'price_list_rate' => '5000', 'rate' => '5000', 'amount' => '-5000', 'net_amount' => '-5000'],
        ]);
        $put('Sales Taxes and Charges', [['parent' => 'ACC-SINV-2025-00005', 'idx' => 1, 'account_head' => 'Sales - S', 'rate' => '10', 'description' => 'Tax 10%', 'included_in_print_rate' => 0, 'tax_amount' => '6000']]);
        $put('Payment Schedule', [['parent' => 'ACC-SINV-2025-00005', 'idx' => 1, 'due_date' => '2025-03-15', 'invoice_portion' => '50', 'payment_amount' => '33000', 'outstanding' => '0'],
            ['parent' => 'ACC-SINV-2025-00005', 'idx' => 2, 'due_date' => '2025-04-01', 'invoice_portion' => '50', 'payment_amount' => '33000', 'outstanding' => '26000']]);
        $gl('Sales Invoice', 'ACC-SINV-2025-00005', '2025-03-01', [['Debtors - S', '66000', '0', 'Customer', 'CUST-0002'], ['Sales - S', '0', '66000'], ['Cost of Goods Sold - S', '44000', '0'], ['Stock In Hand - S', '0', '44000']]);
        $sle('Sales Invoice', 'ACC-SINV-2025-00005', '2025-03-01', 'Sofia Center - S', '-4', '6', '66000', '-44000');
        $gl('Sales Invoice', 'ACC-SINV-RET-2025-00001', '2025-03-05', [['Sales - S', '15000', '0'], ['Debtors - S', '0', '15000', 'Customer', 'CUST-0002'], ['Stock In Hand - S', '11000', '0'], ['Cost of Goods Sold - S', '0', '11000']]);
        $sle('Sales Invoice', 'ACC-SINV-RET-2025-00001', '2025-03-05', 'Sofia Center - S', '1', '7', '77000', '11000');
        $gl('Sales Invoice', 'ACC-SINV-RET-2025-00002', '2025-03-06', [['Sales - S', '5000', '0'], ['Cash - S', '0', '5000']]);

        // Money: from the customer into a cash box with no payment method in ERPNext, and to the supplier in cash.
        $pay = ['source_exchange_rate' => '1', 'target_exchange_rate' => '1', 'paid_from_account_currency' => 'IQD', 'paid_to_account_currency' => 'IQD', 'reference_no' => null, 'reference_date' => null, 'difference_amount' => '0', 'remarks' => null, 'docstatus' => 1];
        $put('Payment Entry', [
            $stamp('2025-03-10') + $pay + ['name' => 'ACC-PAY-2025-00007', 'payment_type' => 'Receive', 'party_type' => 'Customer', 'party' => 'CUST-0002', 'posting_date' => '2025-03-10',
                'paid_from' => 'Debtors - S', 'paid_to' => 'Cash - Qaladiza - S', 'paid_amount' => '25000', 'received_amount' => '25000', 'base_paid_amount' => '25000', 'base_received_amount' => '25000',
                'mode_of_payment' => null, 'total_allocated_amount' => '25000', 'unallocated_amount' => '0'],
            $stamp('2025-03-11') + $pay + ['name' => 'ACC-PAY-2025-00008', 'payment_type' => 'Pay', 'party_type' => 'Supplier', 'party' => 'SUP-0001', 'posting_date' => '2025-03-11',
                'paid_from' => 'Cash - S', 'paid_to' => 'Creditors - S', 'paid_amount' => '50000', 'received_amount' => '50000', 'base_paid_amount' => '50000', 'base_received_amount' => '50000',
                'mode_of_payment' => 'Cash', 'total_allocated_amount' => '50000', 'unallocated_amount' => '0'],
        ]);
        $put('Payment Entry Reference', [['parent' => 'ACC-PAY-2025-00007', 'idx' => 1, 'reference_doctype' => 'Sales Invoice', 'reference_name' => 'ACC-SINV-2025-00005', 'allocated_amount' => '25000', 'outstanding_amount' => '51000', 'exchange_rate' => '1'],
            ['parent' => 'ACC-PAY-2025-00008', 'idx' => 1, 'reference_doctype' => 'Purchase Invoice', 'reference_name' => 'ACC-PINV-2025-00001', 'allocated_amount' => '50000', 'outstanding_amount' => '110000', 'exchange_rate' => '1']]);
        $gl('Payment Entry', 'ACC-PAY-2025-00007', '2025-03-10', [['Cash - Qaladiza - S', '25000', '0'], ['Debtors - S', '0', '25000', 'Customer', 'CUST-0002']]);
        $gl('Payment Entry', 'ACC-PAY-2025-00008', '2025-03-11', [['Creditors - S', '50000', '0', 'Supplier', 'SUP-0001'], ['Cash - S', '0', '50000']]);

        // Opening capital; two tins moved to transit; a count finds 4 where 5 were left.
        $put('Journal Entry', [$stamp('2025-01-01') + ['name' => 'ACC-JV-2025-00003', 'docstatus' => 1, 'remarks' => null, 'posting_date' => '2025-01-01', 'voucher_type' => 'Opening Entry',
            'title' => 'Opening', 'total_debit' => '1000000', 'total_credit' => '1000000', 'user_remark' => 'Capital']]);
        $put('Journal Entry Account', [['parent' => 'ACC-JV-2025-00003', 'idx' => 1, 'account' => 'Cash - S', 'cost_center' => 'Main - S', 'debit_in_account_currency' => '1000000', 'credit_in_account_currency' => '0', 'exchange_rate' => '1', 'debit' => '1000000', 'credit' => '0', 'user_remark' => null],
            ['parent' => 'ACC-JV-2025-00003', 'idx' => 2, 'account' => 'Retained Earnings - S', 'cost_center' => 'Main - S', 'debit_in_account_currency' => '0', 'credit_in_account_currency' => '1000000', 'exchange_rate' => '1', 'debit' => '0', 'credit' => '1000000', 'user_remark' => null]]);
        $gl('Journal Entry', 'ACC-JV-2025-00003', '2025-01-01', [['Cash - S', '1000000', '0'], ['Retained Earnings - S', '0', '1000000']]);
        $put('Stock Entry', [$stamp('2025-04-02') + ['name' => 'MAT-STE-2025-00002', 'docstatus' => 1, 'remarks' => null, 'purpose' => 'Material Transfer', 'stock_entry_type' => 'Material Transfer',
            'posting_date' => '2025-04-02', 'from_warehouse' => 'Sofia Center - S', 'to_warehouse' => 'Goods In Transit - S', 'total_outgoing_value' => '22000', 'total_incoming_value' => '22000']]);
        $put('Stock Entry Detail', [['parent' => 'MAT-STE-2025-00002', 'idx' => 1, 'item_code' => 'MILK', 's_warehouse' => 'Sofia Center - S', 't_warehouse' => 'Goods In Transit - S', 'qty' => '2', 'uom' => 'Nos',
            'conversion_factor' => '1', 'transfer_qty' => '2', 'basic_rate' => '11000', 'amount' => '22000', 'expense_account' => 'Stock Adjustment - S', 'cost_center' => 'Main - S']]);
        $sle('Stock Entry', 'MAT-STE-2025-00002', '2025-04-02', 'Sofia Center - S', '-2', '5', '55000', '-22000');
        $sle('Stock Entry', 'MAT-STE-2025-00002', '2025-04-02', 'Goods In Transit - S', '2', '2', '22000', '22000', '10:00:01');
        $put('Stock Reconciliation', [$stamp('2025-04-03') + ['name' => 'MAT-RECO-2025-00001', 'docstatus' => 1, 'remarks' => null, 'purpose' => 'Stock Reconciliation', 'posting_date' => '2025-04-03',
            'expense_account' => 'Stock Adjustment - S', 'difference_amount' => '-11000']]);
        $put('Stock Reconciliation Item', [['parent' => 'MAT-RECO-2025-00001', 'idx' => 1, 'item_code' => 'MILK', 'warehouse' => 'Sofia Center - S', 'qty' => '4', 'valuation_rate' => '11000',
            'current_qty' => '5', 'current_valuation_rate' => '11000', 'amount_difference' => '-11000']]);
        $gl('Stock Reconciliation', 'MAT-RECO-2025-00001', '2025-04-03', [['Stock Adjustment - S', '11000', '0'], ['Stock In Hand - S', '0', '11000']]);
        $sle('Stock Reconciliation', 'MAT-RECO-2025-00001', '2025-04-03', 'Sofia Center - S', '0', '4', '44000', '-11000'); // ERPNext: a count moves nothing, it states the quantity

        $put('Bin', [['item_code' => 'MILK', 'warehouse' => 'Sofia Center - S', 'actual_qty' => '4.000000000', 'valuation_rate' => '11000', 'stock_value' => '44000'],
            ['item_code' => 'MILK', 'warehouse' => 'Goods In Transit - S', 'actual_qty' => '2.000000000', 'valuation_rate' => '11000', 'stock_value' => '22000']]);
        $put('POS Invoice', [['name' => 'POS-1', 'company' => 'Sofia', 'docstatus' => 1], ['name' => 'POS-2', 'company' => 'Sofia', 'docstatus' => 1]]);

        return $db;
    }
}
