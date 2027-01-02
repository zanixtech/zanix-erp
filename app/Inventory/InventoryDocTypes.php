<?php

namespace App\Inventory;

use App\Inventory\Controllers\BatchController;
use App\Inventory\Controllers\ItemAttributeController;
use App\Inventory\Controllers\ItemController;
use App\Inventory\Controllers\ItemGroupController;
use App\Inventory\Controllers\LandedCostController;
use App\Inventory\Controllers\ProductBundleController;
use App\Inventory\Controllers\SerialNoController;
use App\Inventory\Controllers\StockEntryController;
use App\Inventory\Controllers\StockReconciliationController;
use App\Inventory\Controllers\WarehouseController;
use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;
use App\Metadata\NamingRule;

/** Doc types of the Inventory module (spec §6.2). */
final class InventoryDocTypes
{
    public const VALUATION_METHODS = ['FIFO', 'Moving Average'];

    public const RECEIPT = 'Material Receipt';

    public const ISSUE = 'Material Issue';

    public const TRANSFER = 'Material Transfer';

    public static function register(DocTypeRegistry $registry): void
    {
        $registry->register('uom', fn () => DocTypeDefinition::make('uom', 'uoms')
            ->module('stock')->label('Unit of Measure')->titleField('uom_name')->enabledField('is_enabled')
            ->fields([
                Field::data('uom_name', 'Unit')->required()->unique()->translatable()->inListView()->inSearch()
                    ->description('For example Piece, Box, Carton, Kg.'),
                Field::make('must_be_whole_number', FieldType::Check, 'Whole Numbers Only')->inListView()
                    ->description('On: quantities in this unit can\'t have decimals (pieces). Off: they can (kilograms).'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('item_group', fn () => DocTypeDefinition::make('item_group', 'item_groups')
            ->module('stock')->label('Item Group')->titleField('item_group_name')
            ->controller(ItemGroupController::class)
            ->fields([
                Field::data('item_group_name', 'Item Group Name')->required()->unique()->translatable()->inListView()->inSearch(),
                Field::link('parent_item_group_id', 'item_group', 'Parent Group')->inListView()->linkFilters(['is_group' => true]),
                Field::make('is_group', FieldType::Check, 'Is Group')->inListView()->inFilter()
                    ->description('Groups hold other groups; items go in any group.'),
                Field::table('taxes', 'item_tax', 'Item Taxes')
                    ->description('Tax rates for items in this group (and groups inside it), unless an item has its own.'),
            ]));

        $registry->register('warehouse', fn () => DocTypeDefinition::make('warehouse', 'warehouses')
            ->module('stock')->label('Warehouse')->titleField('warehouse_name')->enabledField('is_enabled')
            ->companyScoped()->controller(WarehouseController::class)
            ->fields([
                Field::data('warehouse_name', 'Warehouse Name')->required()->translatable()->inListView()->inSearch()
                    ->description('For example Erbil Warehouse or Sulaymaniyah Shop.'),
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::link('parent_warehouse_id', 'warehouse', 'Parent Warehouse')->inListView()
                    ->linkFilters(['is_group' => true, 'company_id' => '$company_id']),
                Field::column('column_break_1'),
                Field::make('is_group', FieldType::Check, 'Is Group')->inFilter()
                    ->description('Groups hold other warehouses; stock is kept in warehouses that are not groups.'),
                Field::make('is_transit', FieldType::Check, 'In Transit')->inListView()->inFilter()
                    ->description('Goods on the road between warehouses wait here until the receiving side confirms.'),
                Field::make('is_damaged', FieldType::Check, 'Damaged Goods')->inFilter()
                    ->description('Keeps goods that came back damaged apart: nothing is sold from it. A sales return makes one by itself.'),
                Field::link('branch_id', 'branch', 'Branch')->inFilter()->linkFilters(['company_id' => '$company_id']),
                Field::link('account_id', 'account', 'Stock Account')->linkFilters(['company_id' => '$company_id', 'is_group' => false, 'account_type' => 'Stock'])
                    ->description('Where the value of its stock is posted, e.g. a stock account per shop. Empty: its parent warehouse\'s, else the company\'s.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                Field::section('van_section', 'Sales Van'),
                Field::make('is_van', FieldType::Check, 'Sales Van')->inListView()->inFilter()
                    ->description('A van that sells from its own stock. Restrict its rep to this warehouse under Users → Restrictions.'),
                Field::data('sales_rep', 'Sales Rep'),
                Field::link('van_payment_method_id', 'payment_method', 'Cash Collected With')->linkFilters(['company_id' => '$company_id'])
                    ->description('A payment method on the van\'s own cash account, e.g. "Van 1 Cash". The rep\'s collections go there until handed in.'),
                Field::link('load_from_warehouse_id', 'warehouse', 'Loads From')->linkFilters(['company_id' => '$company_id', 'is_group' => false])
                    ->description('The warehouse the van is loaded from and unloaded back to.'),
            ]));

        $registry->register('batch', fn () => DocTypeDefinition::make('batch', 'batches')
            ->module('stock')->label('Batch')->titleField('batch_no')->subtitleField('expiry_date')->enabledField('is_enabled')
            ->controller(BatchController::class)
            ->fields([
                Field::data('batch_no', 'Batch Number')->required()->inListView()->inSearch(),
                Field::link('item_id', 'item', 'Item')->required()->inListView()->inFilter()->linkFilters(['has_batch_no' => true]),
                Field::column('column_break_1'),
                Field::make('manufacturing_date', FieldType::Date, 'Manufacturing Date'),
                Field::make('expiry_date', FieldType::Date, 'Expiry Date')->inListView()->inFilter()
                    ->description('Stock from an expired batch can\'t be issued or transferred.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('serial_no', fn () => DocTypeDefinition::make('serial_no', 'serial_nos')
            ->module('stock')->label('Serial Number')->titleField('serial_no')
            ->controller(SerialNoController::class)
            ->fields([
                Field::data('serial_no', 'Serial Number')->required()->inListView()->inSearch(),
                Field::link('item_id', 'item', 'Item')->required()->inListView()->inFilter()->linkFilters(['has_serial_no' => true]),
                Field::link('batch_id', 'batch', 'Batch')->readOnly(),
                Field::column('column_break_1'),
                Field::link('warehouse_id', 'warehouse', 'Warehouse')->readOnly()->inListView()->inFilter()
                    ->description('Where it is now; empty when it is not in stock.'),
                Field::data('status')->length(20)->readOnly()->inListView()->inFilter(),
            ]));

        $registry->register('item_attribute_value', fn () => DocTypeDefinition::make('item_attribute_value', 'item_attribute_values')
            ->module('stock')->label('Attribute Value')->child()
            ->fields([
                Field::data('attribute_value', 'Value')->required()->inListView(),
                Field::data('abbreviation', 'Short Code')->length(20)->inListView()
                    ->description('Optional: used in the code of a variant that has no name, e.g. RED or L.'),
            ]));

        $registry->register('item_attribute', fn () => DocTypeDefinition::make('item_attribute', 'item_attributes')
            ->module('stock')->label('Item Attribute')->titleField('attribute_name')
            ->controller(ItemAttributeController::class)
            ->fields([
                Field::data('attribute_name', 'Attribute')->required()->unique()->translatable()->inListView()->inSearch()
                    ->description('For example Colour, Size, Material or Style.'),
                Field::make('allows_several', FieldType::Check, 'Allows Several Values')->inListView()
                    ->description('On: one variant can have several of its values, e.g. the modules in a plan. Off: one value each, e.g. a size.'),
                Field::table('values', 'item_attribute_value', 'Values')->required(),
            ]));

        $registry->register('item_variant_attribute', fn () => DocTypeDefinition::make('item_variant_attribute', 'item_variant_attributes')
            ->module('stock')->label('Item Variant Attribute')->child()
            ->fields([
                Field::link('attribute_id', 'item_attribute', 'Attribute')->required()->inListView(),
                Field::data('attribute_value', 'Value')->length(500)->inListView()
                    ->description('The variant\'s value, or values separated by commas when the attribute allows several.'),
            ]));

        $registry->register('item_default', fn () => DocTypeDefinition::make('item_default', 'item_defaults')
            ->module('stock')->label('Item Default')->child()
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inListView(),
                Field::link('default_warehouse_id', 'warehouse', 'Warehouse')->inListView()->linkFilters(['is_group' => false]),
                Field::link('income_account_id', 'account', 'Sales Account')->inListView()->linkFilters(['is_group' => false, 'root_type' => 'Income']),
                Field::link('expense_account_id', 'account', 'Expense Account')->inListView()->linkFilters(['is_group' => false]),
            ]));

        $registry->register('item_barcode', fn () => DocTypeDefinition::make('item_barcode', 'item_barcodes')
            ->module('stock')->label('Item Barcode')->child()
            ->fields([
                Field::data('barcode')->required()->inListView()->inSearch(), // unique in the database; ItemController names the item that has it
                Field::link('uom_id', 'uom', 'Unit')->inListView()
                    ->description('Empty: the stock unit. Choose Set or Carton for the barcode on a set or a carton.'),
                Field::select('barcode_type', ['EAN', 'UPC', 'Code 128', 'Other'], 'Type')->inListView(),
            ]));

        $registry->register('item_uom', fn () => DocTypeDefinition::make('item_uom', 'item_uoms')
            ->module('stock')->label('Item Unit')->child()
            ->fields([
                Field::link('uom_id', 'uom', 'Unit')->required()->inListView(),
                Field::make('conversion_factor', FieldType::Float, 'Conversion Factor')->required()->inListView()
                    ->description('How many stock units are in one of this unit, e.g. 24 when a carton holds 24 pieces.'),
            ]));

        $registry->register('brand', fn () => DocTypeDefinition::make('brand', 'brands')
            ->module('stock')->label('Brand')->titleField('brand_name')
            ->fields([Field::data('brand_name', 'Brand')->required()->unique()->inListView()->inSearch()]));

        $registry->register('item', fn () => DocTypeDefinition::make('item', 'items')
            ->module('stock')->label('Item')->naming(NamingRule::ManualOrSeries)->titleField('item_name')->enabledField('is_enabled')
            ->controller(ItemController::class)
            ->fields([
                Field::data('item_name', 'Item Name')->required()->translatable()->inListView()->inSearch(),
                Field::link('item_group_id', 'item_group', 'Item Group')->required()->inListView()->inFilter(),
                Field::link('brand_id', 'brand', 'Brand')->inFilter(),
                Field::link('stock_uom_id', 'uom', 'Stock Unit')->required()->inListView()
                    ->description('The unit stock is counted in, usually the smallest one you sell (e.g. Piece).'),
                Field::table('uoms', 'item_uom', 'Other Units') // right under the stock unit: ItemController::inlineTables()
                    ->description('Units you buy or sell in besides the stock unit, e.g. Carton = 24.'),
                Field::column('column_break_1'),
                Field::make('is_stock_item', FieldType::Check, 'Keep Stock')->default('1')->inFilter()
                    ->description('Off for services and other things you don\'t count, e.g. delivery.'),
                Field::select('valuation_method', self::VALUATION_METHODS, 'Costing Method')
                    ->description('Leave empty to use the company\'s method.'),
                Field::make('has_batch_no', FieldType::Check, 'Has Batch Numbers'),
                Field::make('has_serial_no', FieldType::Check, 'Has Serial Numbers'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                // One question on the form (ItemController::formChoices): no variants, has variants, or a variant of an item.
                Field::section('variants_section', 'Variants'),
                Field::make('has_variants', FieldType::Check, 'Has Variants')->inFilter()
                    ->description('A template: its variants (e.g. each colour and size) are the items that are bought, sold and counted.'),
                Field::column('column_break_2'),
                Field::link('variant_of_id', 'item', 'Variant Of')->inFilter()->linkFilters(['has_variants' => true])
                    ->description('The main item, e.g. T-shirt for T-shirt-XL-Red.'),
                Field::section('attributes_section', ''),
                Field::table('attributes', 'item_variant_attribute', 'Attributes')
                    ->description('This variant\'s value for each attribute of the main item.'),
                Field::section('description_section', 'Description'),
                Field::make('description', FieldType::Text, 'Description'),
                // The rest in tabs (Aga, 2026-12-30); what comes before is the "Details" tab.
                Field::tab('barcodes_tab', 'Barcodes'),
                Field::table('barcodes', 'item_barcode', 'Barcodes')
                    ->description('An item can have several barcodes, separate from its code. One with a unit sells that unit at the till, e.g. a set.'),
                Field::tab('defaults_tab', 'Defaults'),
                Field::table('item_defaults', 'item_default', 'Defaults per Company')
                    ->description('The warehouse, sales account and expense account this item uses in each company. Empty: the company\'s.'),
                Field::tab('taxes_tab', 'Taxes'),
                Field::table('taxes', 'item_tax', 'Item Taxes')
                    ->description('This item\'s tax rates, one template per company. Empty: its item group\'s.'),
            ]));

        $registry->register('stock_entry_detail', fn () => DocTypeDefinition::make('stock_entry_detail', 'stock_entry_details')
            ->module('stock')->label('Stock Entry Item')->child()
            ->fields([
                Field::link('item_id', 'item', 'Item')->required()->inListView()->linkFilters(['is_stock_item' => true, 'has_variants' => false]),
                Field::link('s_warehouse_id', 'warehouse', 'From Warehouse')->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::link('t_warehouse_id', 'warehouse', 'To Warehouse')->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('qty', FieldType::Float, 'Quantity')->required()->inListView(),
                Field::link('uom_id', 'uom', 'Unit')->inListView()->description('Empty: the item\'s stock unit.'),
                Field::link('batch_id', 'batch', 'Batch')->inListView()->linkFilters(['item_id' => '$item_id'])
                    ->description('For items with batch numbers. Receiving: type a new batch under Stock → Batch first.'),
                Field::make('serial_nos', FieldType::Text, 'Serial Numbers')
                    ->description('For items with serial numbers: one per line, as many as the quantity.'),
                Field::make('basic_rate', FieldType::Currency, 'Rate')->inListView()
                    ->description('Cost per unit. Needed when receiving; worked out from stock when issuing or transferring.'),
                Field::make('conversion_factor', FieldType::Float, 'Conversion Factor')->readOnly(),
                Field::make('transfer_qty', FieldType::Float, 'Quantity in Stock Unit')->readOnly(),
                Field::make('amount', FieldType::Currency, 'Amount')->readOnly(),
                Field::link('expense_account_id', 'account', 'Difference Account')
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('The other side of the entry for receipts and issues; empty uses the company\'s stock adjustment account.'),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::link('final_warehouse_id', 'warehouse', 'Final Warehouse')->readOnly()
                    ->description('Where goods sent through transit are going.'),
                Field::make('received_qty', FieldType::Float, 'Received')->readOnly(),
            ]));

        $registry->register('stock_entry', fn () => DocTypeDefinition::make('stock_entry', 'stock_entries')
            ->module('stock')->label('Stock Entry')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('total_value')->companyScoped()->submittable()
            ->controller(StockEntryController::class)
            ->fields([
                Field::select('stock_entry_type', [self::RECEIPT, self::ISSUE, self::TRANSFER], 'Type')->required()->default(self::RECEIPT)->inListView()->inFilter()
                    ->description('Receipt: stock comes in. Issue: stock goes out (used, damaged, given away). Transfer: from one warehouse to another.'),
                Field::make('posting_date', FieldType::Date, 'Posting Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::column('column_break_1'),
                Field::link('from_warehouse_id', 'warehouse', 'Default From Warehouse')
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Used for rows that leave it empty.'),
                Field::link('to_warehouse_id', 'warehouse', 'Default To Warehouse')
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('add_to_transit', FieldType::Check, 'Send Through Transit')
                    ->description('Transfers only: the goods wait in the in-transit warehouse until the receiving side confirms they arrived.'),
                Field::link('transit_warehouse_id', 'warehouse', 'Transit Warehouse')
                    ->linkFilters(['is_transit' => true, 'company_id' => '$company_id'])
                    ->description('Empty: the company\'s in-transit warehouse.'),
                Field::link('outgoing_stock_entry_id', 'stock_entry', 'Receives')->readOnly()->inFilter(),
                Field::data('transit_status', 'Transit Status')->length(20)->readOnly()->inListView()->inFilter(),
                Field::section('items_section', 'Items'),
                Field::table('items', 'stock_entry_detail', 'Items')->required(),
                Field::make('total_value', FieldType::Currency, 'Total Value')->readOnly()->inListView(),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));

        $registry->register('stock_reconciliation_item', fn () => DocTypeDefinition::make('stock_reconciliation_item', 'stock_reconciliation_items')
            ->module('stock')->label('Stock Count Item')->child()
            ->fields([
                Field::link('item_id', 'item', 'Item')->required()->inListView()->linkFilters(['is_stock_item' => true, 'has_variants' => false]),
                Field::link('warehouse_id', 'warehouse', 'Warehouse')->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('qty', FieldType::Float, 'Counted Quantity')->required()->inListView()
                    ->description('In the item\'s stock unit.'),
                Field::make('valuation_rate', FieldType::Currency, 'Valuation Rate')->inListView()
                    ->description('Empty keeps the current cost. Needed for items with no cost yet.'),
                Field::make('current_qty', FieldType::Float, 'Quantity in Books')->readOnly()->inListView(),
                Field::make('current_valuation_rate', FieldType::Float, 'Current Rate')->readOnly(),
                Field::make('amount_difference', FieldType::Currency, 'Value Difference')->readOnly()->inListView(),
            ]));

        $registry->register('stock_reconciliation', fn () => DocTypeDefinition::make('stock_reconciliation', 'stock_reconciliations')
            ->module('stock')->label('Stock Count')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('difference_amount')->companyScoped()->submittable()
            ->controller(StockReconciliationController::class)
            ->fields([
                Field::select('purpose', ['Stock Count', 'Opening Stock'], 'Purpose')->required()->default('Stock Count')->inListView()->inFilter()
                    ->description('Opening Stock: what you had when you started using Zanix.'),
                Field::make('posting_date', FieldType::Date, 'Count Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::column('column_break_1'),
                Field::link('warehouse_id', 'warehouse', 'Warehouse')->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Used for rows that leave it empty, and by "Fetch items".'),
                Field::link('difference_account_id', 'account', 'Difference Account')
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Where the difference in value goes. Empty: the stock adjustment account (counts) or the opening stock account (opening stock).'),
                Field::section('items_section', 'Items'),
                Field::table('items', 'stock_reconciliation_item', 'Items')->required(),
                Field::make('difference_amount', FieldType::Currency, 'Total Difference')->readOnly()->inListView(),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));

        $registry->register('product_bundle_item', fn () => DocTypeDefinition::make('product_bundle_item', 'product_bundle_items')
            ->module('stock')->label('Bundle Item')->child()
            ->fields([
                Field::link('item_id', 'item', 'Item')->required()->inListView()->linkFilters(['has_variants' => false, 'has_batch_no' => false, 'has_serial_no' => false]),
                Field::make('qty', FieldType::Float, 'Quantity')->required()->inListView()->description('How many of it are in one bundle.'),
            ]));

        $registry->register('product_bundle', fn () => DocTypeDefinition::make('product_bundle', 'product_bundles')
            ->module('stock')->label('Product Bundle')->titleField('bundle_name')->enabledField('is_enabled')
            ->controller(ProductBundleController::class)
            ->fields([
                Field::data('bundle_name', 'Bundle Name')->required()->inListView()->inSearch()
                    ->description('Any name, e.g. Summer Set. Invoices and the till show it.'),
                // The item the bundle is sold as: made with the bundle, or an existing one given by the API or an import.
                Field::link('item_id', 'item', 'Bundle Item')->unique()->hidden()->linkFilters(['is_stock_item' => false, 'has_variants' => false]),
                Field::data('barcode', 'Barcode')->description('Optional: the barcode on the packed bundle, to scan it at the till.'),
                Field::column('column_break_1'),
                // The bundle item's own price and barcode, not copies (ProductBundleController::liveValues).
                Field::make('price', FieldType::Currency, 'Price')
                    ->description('For one whole bundle, in your main selling price list. It is also under Item Price, where other price lists can have their own.'),
                Field::make('separate_price', FieldType::Currency, 'Price if Bought Separately')->readOnly()
                    ->description('What its items cost one by one today. Empty while one of them has no price.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inListView()->inFilter(),
                Field::section('items_section', 'Items in the Bundle'),
                Field::table('items', 'product_bundle_item', 'Items in the Bundle')->required(),
            ]));

        $registry->register('landed_cost_receipt', fn () => DocTypeDefinition::make('landed_cost_receipt', 'landed_cost_receipts')
            ->module('stock')->label('Landed Cost Receipt')->child()
            ->fields([
                Field::select('receipt_type', ['purchase_receipt', 'purchase_invoice'], 'Type')->required()->default('purchase_receipt')->inListView()
                    ->description('A purchase receipt, or a purchase invoice that added the goods to stock.'),
                Field::data('receipt_name', 'Document')->required()->inListView()->description('Its number, e.g. MAT-PRE-2026-00001.'),
                Field::make('receipt_id', FieldType::Int, 'Document ID')->hidden(),
            ]));

        $registry->register('landed_cost_charge', fn () => DocTypeDefinition::make('landed_cost_charge', 'landed_cost_charges')
            ->module('stock')->label('Landed Cost Charge')->child()
            ->fields([
                Field::link('account_id', 'account', 'Account')->required()->inListView()->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Where the charge was booked, e.g. Freight or Customs (cleared into stock).'),
                Field::data('description')->inListView(),
                Field::make('amount', FieldType::Currency, 'Amount')->required()->inListView()->description('In the company\'s currency.'),
            ]));

        $registry->register('landed_cost_item', fn () => DocTypeDefinition::make('landed_cost_item', 'landed_cost_items')
            ->module('stock')->label('Landed Cost Item')->child()
            ->fields([
                Field::data('receipt_name', 'Document')->readOnly()->inListView(),
                Field::link('item_id', 'item', 'Item')->readOnly()->inListView(),
                Field::make('qty', FieldType::Float, 'Quantity')->readOnly()->inListView(),
                Field::make('amount', FieldType::Currency, 'Cost')->readOnly()->inListView(),
                Field::make('applicable_charges', FieldType::Currency, 'Added Cost')->readOnly()->inListView(),
                Field::data('receipt_type', 'Type')->readOnly(),
                Field::make('receipt_line_id', FieldType::Int, 'Line')->readOnly(),
            ]));

        $registry->register('landed_cost_voucher', fn () => DocTypeDefinition::make('landed_cost_voucher', 'landed_cost_vouchers')
            ->module('stock')->label('Landed Cost Voucher')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('total_charges')->companyScoped()->submittable()
            ->controller(LandedCostController::class)
            ->fields([
                Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::column('column_break_1'),
                Field::select('distribute_by', ['Amount', 'Quantity'], 'Distribute By')->required()->default('Amount')
                    ->description('Share the charges by each line\'s cost, or by its quantity.'),
                Field::make('total_charges', FieldType::Currency, 'Total Charges')->readOnly()->inListView(),
                Field::section('receipts_section', 'Receipts'),
                Field::table('receipts', 'landed_cost_receipt', 'Receipts')->required(),
                Field::section('charges_section', 'Charges'),
                Field::table('charges', 'landed_cost_charge', 'Charges')->required()->description('For example shipping and customs.'),
                Field::section('items_section', 'Items'),
                Field::table('items', 'landed_cost_item', 'Items')->description('Filled in when you save: each received line and the cost added to it.'),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));
    }
}
