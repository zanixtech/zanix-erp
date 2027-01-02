<?php

namespace App\Selling;

use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;
use App\Metadata\NamingRule;
use App\Selling\Controllers\ChequeController;
use App\Selling\Controllers\CustomerAdjustmentController;
use App\Selling\Controllers\CustomerBalanceTransferController;
use App\Selling\Controllers\CustomerController;
use App\Selling\Controllers\CustomerVisitController;
use App\Selling\Controllers\DeliveryNoteController;
use App\Selling\Controllers\InvoiceDiscountController;
use App\Selling\Controllers\ItemPriceController;
use App\Selling\Controllers\LoyaltyProgramController;
use App\Selling\Controllers\PartyGroupController;
use App\Selling\Controllers\PaymentEntryController;
use App\Selling\Controllers\PaymentTermsController;
use App\Selling\Controllers\PriceListController;
use App\Selling\Controllers\PricingRuleController;
use App\Selling\Controllers\PurchaseInvoiceController;
use App\Selling\Controllers\PurchaseOrderController;
use App\Selling\Controllers\PurchaseReceiptController;
use App\Selling\Controllers\PurchaseRequestController;
use App\Selling\Controllers\PurchaseReturnController;
use App\Selling\Controllers\QuotationController;
use App\Selling\Controllers\ReferralCodeController;
use App\Selling\Controllers\ReferralRewardController;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\Controllers\SalesOrderController;
use App\Selling\Controllers\SalesPersonController;
use App\Selling\Controllers\SalesReturnController;
use App\Selling\Controllers\SupplierController;
use App\Selling\Controllers\TerritoryController;

/** Parties and prices for Selling and Buying (spec §6.3). */
final class SellingDocTypes
{
    public static function register(DocTypeRegistry $registry): void
    {
        foreach (['customer_group' => ['selling', 'Customer Group', 'customer_groups'], 'supplier_group' => ['buying', 'Supplier Group', 'supplier_groups']] as $name => [$module, $label, $table]) {
            $registry->register($name, fn () => DocTypeDefinition::make($name, $table)
                ->module($module)->label($label)->titleField($name.'_name')
                ->controller(PartyGroupController::class)
                ->fields([
                    Field::data($name.'_name', $label.' Name')->required()->unique()->translatable()->inListView()->inSearch(),
                    Field::link('parent_'.$name.'_id', $name, 'Parent Group')->inListView()->linkFilters(['is_group' => true]),
                    Field::make('is_group', FieldType::Check, 'Is Group')->inListView()->inFilter(),
                ]));
        }

        $registry->register('territory', fn () => DocTypeDefinition::make('territory', 'territories')
            ->module('selling')->label('Territory')->titleField('territory_name')
            ->controller(TerritoryController::class)
            ->fields([
                Field::data('territory_name', 'Territory Name')->required()->unique()->translatable()->inListView()->inSearch()
                    ->description('For example Erbil, or a zone inside it.'),
                Field::link('parent_territory_id', 'territory', 'Parent Territory')->inListView()->inFilter()->linkFilters(['is_group' => true]),
                Field::make('is_group', FieldType::Check, 'Is Group')->inListView()->inFilter()
                    ->description('Tick it when other territories go inside this one, e.g. Erbil holding its zones.'),
                Field::section('accounts_section', 'Accounts'),
                Field::table('accounts', 'territory_account', 'Accounts')
                    ->description('Per company: the accounts its sales post to. A territory without a row uses the one above it (Erbil Zone 1 uses Erbil\'s).'),
            ]));

        $registry->register('territory_account', fn () => DocTypeDefinition::make('territory_account', 'territory_accounts')
            ->module('selling')->label('Territory Account')->child()
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inListView(),
                Field::link('receivable_account_id', 'account', 'Receivable Account')->inListView()->linkFilters(['is_group' => false, 'root_type' => 'Asset'])
                    ->description('What its customers owe (e.g. Erbil Debtors). New customers in the territory get it.'),
                Field::link('income_account_id', 'account', 'Sales Account')->inListView()->linkFilters(['is_group' => false, 'root_type' => 'Income'])
                    ->description('Every line of its invoices is sold to this account.'),
                Field::link('cogs_account_id', 'account', 'Cost of Goods Account')->linkFilters(['is_group' => false, 'root_type' => 'Expense'])
                    ->description('The cost of what its invoices and delivery notes take out of stock.'),
                Field::link('discount_account_id', 'account', 'Discount Account')->linkFilters(['is_group' => false])
                    ->description('An invoice discount is booked here, and the sale at its full amount. Empty: the discount is taken off the sale.'),
                Field::link('warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'is_damaged' => false])->description('For documents that don\'t choose one.'),
                Field::link('payment_method_id', 'payment_method', 'Cash Payment Method')->linkFilters(['is_enabled' => true])
                    ->description('Where its customers\' money goes (e.g. Erbil Cash) when a payment, an amount paid now or a refund doesn\'t say how.'),
                Field::make('discount_percentage', FieldType::Float, 'Usual Discount (%)')->description('Filled in on new documents for its customers.'),
                Field::make('discount_amount', FieldType::Currency, 'Usual Discount Amount')->description('Instead of a %: an amount off each document.'),
            ]));

        $registry->register('price_list', fn () => DocTypeDefinition::make('price_list', 'price_lists')
            ->module('selling')->label('Price List')->titleField('price_list_name')->enabledField('is_enabled')
            ->controller(PriceListController::class)
            ->fields([
                Field::data('price_list_name', 'Price List Name')->required()->unique()->translatable()->inListView()->inSearch()
                    ->description('For example Retail, Wholesale or Standard Buying.'),
                Field::link('currency_id', 'currency', 'Currency')->required()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::make('selling', FieldType::Check, 'For Selling')->default('1')->inListView()->inFilter(),
                Field::make('buying', FieldType::Check, 'For Buying')->inListView()->inFilter(),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('item_price', fn () => DocTypeDefinition::make('item_price', 'item_prices')
            ->module('selling')->label('Item Price')->dateField('valid_from')
            ->controller(ItemPriceController::class)
            ->fields([
                Field::link('item_id', 'item', 'Item')->required()->inListView()->inFilter(),
                Field::link('price_list_id', 'price_list', 'Price List')->required()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::make('price_list_rate', FieldType::Currency, 'Price')->required()->inListView()
                    ->description('In the price list\'s currency.'),
                Field::link('uom_id', 'uom', 'Unit')->inListView()
                    ->description('Empty: per stock unit; other units are converted. Set a unit to give it its own price (e.g. a carton price).'),
                Field::make('valid_from', FieldType::Date, 'Valid From')->inListView()
                    ->description('Empty: always. The latest price valid on a date is used, so you can enter next month\'s price ahead.'),
            ]));

        $registry->register('customer_credit_limit', fn () => DocTypeDefinition::make('customer_credit_limit', 'customer_credit_limits')
            ->module('selling')->label('Credit Limit')->child()
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inListView(),
                Field::make('credit_limit', FieldType::Currency, 'Credit Limit')->inListView()
                    ->description('In the company\'s currency. Empty: unlimited.'),
            ]));

        $registry->register('customer_account', fn () => DocTypeDefinition::make('customer_account', 'customer_accounts')
            ->module('selling')->label('Customer Account')->child()
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inListView(),
                Field::link('receivable_account_id', 'account', 'Receivable Account')->required()->inListView()->linkFilters(['is_group' => false, 'root_type' => 'Asset']),
            ]));

        $registry->register('customer', fn () => DocTypeDefinition::make('customer', 'customers')
            ->module('selling')->label('Customer')->naming(NamingRule::ManualOrSeries)->titleField('customer_name')->subtitleField('phone')->enabledField('is_enabled')
            ->controller(CustomerController::class)
            ->fields([
                // As tabs (Aga, 2026-12-30); an existing customer's page opens on "Connections" (App\Selling\CustomerOverview).
                Field::tab('basic_tab', 'Basic Info'),
                Field::data('customer_name', 'Customer Name')->required()->translatable()->inListView()->inSearch(),
                Field::link('customer_group_id', 'customer_group', 'Customer Group')->required()->inListView()->inFilter(),
                Field::link('territory_id', 'territory', 'Territory')->inListView()->inFilter()->description('Where the customer is, e.g. Erbil or a zone inside it.'),
                Field::select('party_type', ['Company', 'Individual'], 'Type')->required()->default('Company')->inFilter(),
                Field::column('column_break_1'),
                Field::data('tax_id', 'Tax ID')->length(40)->inSearch()->description('The unified tax number issued by the tax office. Printed on invoices.'),
                Field::link('sales_person_id', 'sales_person', 'Sales Person')->inFilter()->description('Their usual salesperson; new invoices start with them.'),
                Field::link('loyalty_program_id', 'loyalty_program', 'Loyalty Program')->inFilter()->description('Retail customers in a program earn points on their invoices.'),
                Field::link('linked_supplier_id', 'supplier', 'Also a Supplier')
                    ->description('When this customer also sells to you: link their supplier record to see one net balance (Reports → Linked Party Balances).'),
                Field::tab('contact_tab', 'Contact'),
                Field::make('phone', FieldType::Phone, 'Phone')->length(40)->inListView()->inSearch()
                    ->description('Required, and each customer has their own number: 0750 123 4567 and +964 750 123 4567 count as the same.'),
                Field::make('is_walk_in', FieldType::Check, 'Walk-in (no phone)')->default('0')
                    ->description('Only for the till\'s walk-in customer, who has no number. Every other customer needs a phone.'),
                Field::column('contact_column'),
                Field::make('email', FieldType::Email, 'Email'),
                Field::tab('payment_tab', 'Payment & Credit'),
                Field::link('default_price_list_id', 'price_list', 'Price List')->linkFilters(['selling' => true]),
                Field::link('payment_terms_template_id', 'payment_terms_template', 'Payment Terms')->description('For example "Pay within 30 days".'),
                Field::column('payment_column'),
                Field::link('tax_withholding_category_id', 'tax_withholding_category', 'Tax Withholding')
                    ->description('When this customer withholds tax from what they pay you (e.g. 3.3%).'),
                Field::section('credit_section', 'Credit Limits'),
                Field::table('credit_limits', 'customer_credit_limit', 'Credit Limits')
                    ->description('Per company. Sales over the limit are blocked unless a manager approves them. No row: unlimited.'),
                Field::tab('address_tab', 'Address'),
                Field::make('address', FieldType::Text, 'Address'),
                Field::column('address_column'),
                Field::make('latitude', FieldType::Float, 'Latitude')
                    ->description('Where the customer is, for check-ins in the field app. Saved by the first check-in when empty; correct it here if it is wrong.'),
                Field::make('longitude', FieldType::Float, 'Longitude'),
                Field::tab('accounts_tab', 'Default Accounts'),
                Field::table('accounts', 'customer_account', 'Accounts')
                    ->description('Per company: the account what this customer owes is kept in (e.g. Erbil Debtors). No row: the company\'s receivable account. Filled from the territory when it has one.'),
                Field::tab('status_tab', 'Status'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('supplier', fn () => DocTypeDefinition::make('supplier', 'suppliers')
            ->module('buying')->label('Supplier')->naming(NamingRule::ManualOrSeries)->titleField('supplier_name')->subtitleField('phone')->enabledField('is_enabled')
            ->controller(SupplierController::class)
            ->fields([
                Field::data('supplier_name', 'Supplier Name')->required()->translatable()->inListView()->inSearch(),
                Field::link('supplier_group_id', 'supplier_group', 'Supplier Group')->required()->inListView()->inFilter(),
                Field::select('party_type', ['Company', 'Individual'], 'Type')->required()->default('Company')->inFilter(),
                Field::data('tax_id', 'Tax ID')->length(40)->inSearch()->description('The unified tax number issued by the tax office.'),
                Field::column('column_break_1'),
                Field::make('phone', FieldType::Phone, 'Phone')->length(40)->inListView()->inSearch(),
                Field::make('email', FieldType::Email, 'Email'),
                Field::make('address', FieldType::Text, 'Address'),
                Field::link('default_price_list_id', 'price_list', 'Price List')->linkFilters(['buying' => true]),
                Field::link('tax_withholding_category_id', 'tax_withholding_category', 'Tax Withholding')
                    ->description('Tax you deduct from what you pay this supplier (e.g. 3.3%).'),
                Field::link('payment_terms_template_id', 'payment_terms_template', 'Payment Terms'),
                Field::link('default_currency_id', 'currency', 'Currency')->description('The currency this supplier bills in, e.g. USD.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('payment_term', fn () => DocTypeDefinition::make('payment_term', 'payment_terms')
            ->module('accounting')->label('Payment Term')->child()
            ->fields([
                Field::make('invoice_portion', FieldType::Float, 'Portion (%)')->required()->inListView(),
                Field::make('credit_days', FieldType::Int, 'Days After Invoice')->required()->inListView(),
                Field::data('description')->inListView()->description('For example Down payment, or 2nd instalment.'),
            ]));

        $registry->register('payment_terms_template', fn () => DocTypeDefinition::make('payment_terms_template', 'payment_terms_templates')
            ->module('accounting')->label('Payment Terms Template')->titleField('template_name')
            ->controller(PaymentTermsController::class)
            ->fields([
                Field::data('template_name', 'Template Name')->required()->unique()->translatable()->inListView()->inSearch()
                    ->description('For example "Pay within 30 days" or "Half now, half in 60 days".'),
                Field::table('terms', 'payment_term', 'Terms')->required()->description('Portions must add up to 100%.'),
            ]));

        $registry->register('payment_schedule', fn () => DocTypeDefinition::make('payment_schedule', 'payment_schedules')
            ->module('accounting')->label('Payment Schedule')->child()
            ->fields([
                Field::make('due_date', FieldType::Date, 'Due Date')->readOnly()->inListView(),
                Field::make('invoice_portion', FieldType::Float, 'Portion (%)')->readOnly()->inListView(),
                Field::make('payment_amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
                Field::make('outstanding', FieldType::Currency, 'Outstanding')->readOnly()->inListView(),
            ]));

        // Payments planned one by one on a sales invoice; its payment schedule is made from them.
        $registry->register('planned_payment', fn () => DocTypeDefinition::make('planned_payment', 'planned_payments')
            ->module('accounting')->label('Planned Payment')->child()
            ->fields([
                Field::make('due_date', FieldType::Date, 'Due Date')->required()->inListView(),
                Field::make('payment_amount', FieldType::Currency, 'Amount')->required()->inListView(),
            ]));

        $registry->register('credit_allocation', fn () => DocTypeDefinition::make('credit_allocation', 'credit_allocations')
            ->module('accounting')->label('Advance or Credit Used')->child()
            ->fields([
                Field::make('posting_date', FieldType::Date, 'Date')->readOnly()->inListView(),
                Field::data('source_name', 'From')->readOnly()->inListView(),
                Field::data('source_type', 'Kind')->length(40)->readOnly()->hidden(),
                Field::make('source_id', FieldType::Int, 'Source')->readOnly()->hidden(),
                Field::make('amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
            ]));

        $registry->register('invoice_tax', fn () => DocTypeDefinition::make('invoice_tax', 'invoice_taxes')
            ->module('accounting')->label('Invoice Tax')->child()
            ->fields([
                Field::link('account_id', 'account', 'Tax Account')->required()->inListView()->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('rate', FieldType::Float, 'Rate (%)')->required()->inListView(),
                Field::data('description')->inListView(),
                Field::make('included_in_price', FieldType::Check, 'Included in Price')->inListView(),
                Field::make('tax_amount', FieldType::Currency, 'Tax Amount')->readOnly()->inListView(),
            ]));

        foreach (['sales' => ['income_account_id', 'Sales Account', 'Income', 'selling'], 'purchase' => ['expense_account_id', 'Expense Account', null, 'buying']] as $kind => [$account, $accountLabel, $root, $module]) {
            $registry->register("{$kind}_invoice_item", fn () => DocTypeDefinition::make("{$kind}_invoice_item", "{$kind}_invoice_items")
                ->module($module)->label(ucfirst($kind).' Invoice Item')->child()
                ->fields([
                    Field::link('item_id', 'item', 'Item')->required()->inListView()->linkFilters(['has_variants' => false, 'is_enabled' => true]),
                    Field::data('item_name', 'Item Name')->readOnly(),
                    Field::make('qty', FieldType::Float, 'Qty')->required()->inListView(),
                    Field::link('uom_id', 'uom', 'Unit')->inListView(),
                    Field::make('discount_percentage', FieldType::Float, 'Discount (%)')->inListView(),
                    Field::make('discount_amount', FieldType::Currency, 'Discount Amount')->inListView()->description('An amount off the row\'s total. Use this or the percentage.'),
                    Field::make('rate', FieldType::Currency, 'Rate')->inListView()->description('Empty: the price list price, less the discount.'),
                    Field::make('amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
                    Field::make('price_list_rate', FieldType::Currency, 'Price List Rate')->readOnly(),
                    Field::make('conversion_factor', FieldType::Float, 'Conversion Factor')->readOnly(),
                    Field::make('stock_qty', FieldType::Float, 'Quantity in Stock Unit')->readOnly(),
                    Field::make('net_amount', FieldType::Currency, 'Net Amount')->readOnly(),
                    Field::make('is_free_item', FieldType::Check, 'Free')->readOnly()->inListView($kind !== 'sales'), // sales: in the row's panel, leaving the table room
                    Field::link('pricing_rule_id', 'pricing_rule', 'Pricing Rule')->readOnly(),
                    Field::make('rule_discount', FieldType::Float, 'Rule Discount (%)')->readOnly()->hidden(),
                    Field::link($account, 'account', $accountLabel)->linkFilters(array_filter(['is_group' => false, 'company_id' => '$company_id', 'root_type' => $root])),
                    Field::link('warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'is_transit' => false, 'company_id' => '$company_id'] + ($kind === 'sales' ? ['is_damaged' => false] : [])),
                    // A column on sales invoices, so the batch sold can be picked on the line.
                    Field::link('batch_id', 'batch', 'Batch')->linkFilters(['item_id' => '$item_id'])->inListView($kind === 'sales'),
                    Field::make('serial_nos', FieldType::Text, 'Serial Numbers'),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                    Field::make('returned_qty', FieldType::Float, 'Returned')->readOnly(),
                    ...($kind === 'sales' ? [
                        Field::make('so_detail_id', FieldType::Int, 'Sales Order Line')->hidden(),
                        Field::make('dn_detail_id', FieldType::Int, 'Delivery Note Line')->hidden(),
                        Field::make('quotation_detail_id', FieldType::Int, 'Quotation Line')->hidden(),
                        Field::link('expense_account_id', 'account', 'Cost of Goods Account')->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id'])
                            ->description('Empty: the territory\'s, or the company\'s.'),
                        Field::make('distributed_discount_amount', FieldType::Currency, 'Share of the Invoice Discount')->readOnly(),
                        Field::make('free_qty', FieldType::Float, 'Free Quantity')->description('Given free on top of the quantity sold: it leaves stock and isn\'t charged.'),
                        Field::link('free_uom_id', 'uom', 'Unit of the Free Quantity')->description('Empty: the line\'s unit.'),
                        Field::make('is_given_free', FieldType::Check, 'Made From a Free Quantity')->readOnly()->hidden(),
                    ] : [
                        Field::make('po_detail_id', FieldType::Int, 'Purchase Order Line')->hidden(),
                        Field::make('pr_detail_id', FieldType::Int, 'Purchase Receipt Line')->hidden(),
                    ]),
                ]));
        }

        foreach (['sales' => ['customer_id', 'customer', 'Customer', SalesInvoiceController::class, 'selling', 'Sales'],
            'purchase' => ['supplier_id', 'supplier', 'Supplier', PurchaseInvoiceController::class, 'buying', 'Purchase']] as $kind => [$party, $partyType, $partyLabel, $controller, $module, $taxType]) {
            $registry->register("{$kind}_invoice", fn () => DocTypeDefinition::make("{$kind}_invoice", "{$kind}_invoices")
                ->module($module)->label(ucfirst($kind).' Invoice')->naming(NamingRule::Series)
                ->dateField('posting_date')->totalField('grand_total')->companyScoped()->submittable()
                ->controller($controller)
                ->fields(self::invoiceLayout($kind, array_values(array_filter([
                    Field::link($party, $partyType, $partyLabel)->required()->inListView()->inFilter(),
                    Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                    Field::make('due_date', FieldType::Date, 'Due Date')->inListView()->inFilter()
                        ->description('Empty: from the payment terms, or the invoice date.'),
                    $kind === 'purchase' ? Field::data('bill_no', 'Supplier Invoice No.')->inSearch() : null,
                    $kind === 'purchase' ? Field::make('bill_date', FieldType::Date, 'Supplier Invoice Date') : null,
                    Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                    $kind === 'sales' ? Field::link('territory_id', 'territory', 'Territory')->inListView()->inFilter()->fetchFrom('customer_id.territory_id')->readOnly()->description('The customer\'s territory.') : null,
                    Field::column('column_break_1'),
                    Field::link('currency_id', 'currency', 'Currency')->description('Empty: the price list\'s currency.'),
                    Field::make('conversion_rate', FieldType::Float, 'Exchange Rate')
                        ->description('1 of this currency in the company\'s currency. Empty: your rate for the day.'),
                    Field::link('price_list_id', 'price_list', 'Price List')->linkFilters([$kind === 'sales' ? 'selling' : 'buying' => true]),
                    Field::link('tax_template_id', 'tax_template', 'Taxes')->linkFilters(['tax_type' => $taxType, 'company_id' => '$company_id']),
                    Field::link('payment_terms_template_id', 'payment_terms_template', 'Payment Terms'),
                    Field::make('update_stock', FieldType::Check, 'Update Stock')->default('1')
                        ->description($kind === 'sales' ? 'On: this invoice also takes the goods out of stock (no separate delivery).' : 'On: this invoice also adds the goods to stock (no separate receipt).'),
                    Field::link('set_warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'is_transit' => false, 'company_id' => '$company_id'] + ($kind === 'sales' ? ['is_damaged' => false] : []))
                        ->description('For rows that leave it empty.'),
                    $kind === 'sales' ? Field::link('delivery_van_id', 'warehouse', 'Delivery Van')->inFilter()->linkFilters(['is_van' => true, 'is_group' => false, 'company_id' => '$company_id'])
                        ->description('The van that takes the goods to the customer. Empty: the customer collects. It doesn\'t move stock.') : null,
                    Field::section('items_section', 'Items'),
                    Field::table('items', "{$kind}_invoice_item", 'Items')->required(),
                    Field::make('total', FieldType::Currency, 'Total')->readOnly(),
                    ...($kind === 'sales' ? [
                        Field::make('additional_discount_percentage', FieldType::Float, 'Discount (%)')->description('Off the whole document, before taxes. Empty: the territory\'s usual discount.'),
                        Field::make('discount_amount', FieldType::Currency, 'Discount Amount')->description('Instead of a %: an amount off the whole document.'),
                        Field::link('discount_account_id', 'account', 'Discount Account')->readOnly()->description('From the territory: the discount is booked here, and the sale at its full amount.'),
                        Field::link('receivable_account_id', 'account', 'Receivable Account')->readOnly()->description('The customer\'s account, or the company\'s.'),
                    ] : []),
                    Field::section('taxes_section', 'Taxes'),
                    Field::table('taxes', 'invoice_tax', 'Taxes')->description('Filled from the tax template; change rates here for this invoice only.'),
                    Field::section('totals_section', 'Totals'),
                    Field::make('net_total', FieldType::Currency, 'Net Total')->readOnly(),
                    Field::make('total_taxes', FieldType::Currency, 'Total Taxes')->readOnly(),
                    $kind === 'purchase' ? Field::make('withholding_amount', FieldType::Currency, 'Tax Withheld')->readOnly() : null,
                    Field::make('grand_total', FieldType::Currency, 'Grand Total')->readOnly()->inListView(),
                    Field::column('column_break_2'),
                    Field::make('outstanding_amount', FieldType::Currency, 'Outstanding')->readOnly()->inListView(),
                    Field::data('status')->length(20)->readOnly()->inListView()->inFilter(),
                    Field::make('base_grand_total', FieldType::Currency, 'Grand Total (Company Currency)')->readOnly(),
                    Field::make('total_qty', FieldType::Float, 'Total Quantity')->readOnly(),
                    ...($kind === 'sales' ? [
                        Field::section('approval_section', 'Manager Approval'),
                        Field::make('approval_pin', FieldType::Password, 'Manager PIN')
                            ->description('When a discount is above your limit, the customer goes over their credit limit, or money is refunded, a manager types their approval PIN here.'),
                        Field::data('approved_by', 'Approved By')->readOnly(),
                        Field::make('approved_by_id', FieldType::Int, 'Approved By (User)')->readOnly()->hidden(),
                        Field::data('approved_for', 'Approved For')->length(64)->readOnly()->hidden(),
                    ] : []),
                    ...($kind === 'sales' ? [
                        Field::section('pos_review_section', 'Till Review'),
                        Field::make('pos_review', FieldType::Text, 'Needs Review')->readOnly()
                            ->description('Why a manager should look at this till sale (e.g. sold offline after the stock was gone). Mark reviewed when done.'),
                        Field::data('pos_reviewed_by', 'Reviewed By')->readOnly(),
                        Field::section('commission_section', 'Sales Commission'),

                        Field::link('sales_person_id', 'sales_person', 'Sales Person')->inFilter()->linkFilters(['is_enabled' => true])->fetchFrom('customer_id.sales_person_id')
                            ->description('Empty: the customer\'s usual salesperson.'),
                        Field::make('commission_rate', FieldType::Float, 'Commission (%)')->description('Empty: the salesperson\'s rate.'),
                        Field::make('total_commission', FieldType::Currency, 'Commission')->readOnly()->description('In the company\'s currency.'),
                        Field::section('loyalty_section', 'Loyalty Points'),
                        Field::make('loyalty_balance', FieldType::Int, 'Points Available')->readOnly(),
                        Field::make('redeem_points', FieldType::Int, 'Points to Spend')->description('Their value comes off what the customer owes.'),
                        Field::make('loyalty_amount', FieldType::Currency, 'Points Value')->readOnly(),
                        Field::make('loyalty_points', FieldType::Int, 'Points Earned')->readOnly(),
                        Field::section('referral_section', 'Referral'),
                        Field::data('referral_code', 'Referral Code')->description('A code the customer gave (from a person, partner or campaign). Its discount comes off the whole invoice.'),
                        Field::link('referral_code_id', 'referral_code', 'Referral')->readOnly()->hidden(),
                        Field::make('referral_discount', FieldType::Currency, 'Referral Discount')->readOnly(),
                    ] : []),
                    ...($kind === 'sales' ? [
                        Field::section('instalment_section', 'Instalments'),
                        Field::make('instalment_count', FieldType::Int, 'Monthly Instalments')->inFilter()
                            ->description('For a sale paid by instalments, e.g. 10. The payment schedule becomes the down payment and one payment a month.'),
                        Field::make('down_payment', FieldType::Currency, 'Down Payment')->description('Paid at the sale. With "Paid Now", this is what is taken now.'),
                        Field::make('instalment_start', FieldType::Date, 'First Instalment Due')->description('Empty: one month after the invoice date.'),
                        Field::make('remind_customer', FieldType::Check, 'Email the Customer Before Each Due Date')->default('1')
                            ->description('Staff are always reminded. The customer is emailed when they have an email address and your email is set up.'),
                    ] : []),
                    Field::section('paid_now_section', 'Paid Now'),
                    Field::link('paid_now_method_id', 'payment_method', 'Paid With')->linkFilters(['company_id' => '$company_id', 'is_enabled' => true])
                        ->description($kind === 'sales' ? 'When the customer pays now: how. Submitting makes the Payment by itself.' : 'When you pay the supplier now: how. Submitting makes the Payment by itself.'),
                    Field::link('paid_now_account_id', 'account', 'Cash / Bank Account')->fetchFrom('paid_now_method_id.account_id')->readOnly()
                        ->description('The account of the payment method chosen.'),
                    Field::make('paid_now_amount', FieldType::Currency, 'Amount Paid Now')->description($kind === 'sales'
                        ? 'Empty: the whole invoice. Less: the rest stays owed. An amount with "Paid With" empty: paid to the territory\'s cash payment method.'
                        : 'Empty: the whole invoice. Less: the rest stays owed.'),
                    $kind === 'sales' ? Field::make('deposit_amount', FieldType::Currency, 'Deposit Taken Off')->readOnly()->description('From the deposit the customer paid on the order this invoice is for.') : null,
                    Field::section('schedule_section', 'Payment Schedule'),
                    ...($kind === 'sales' ? [
                        Field::select('pay_rest', SalesInvoiceController::PAY_REST, 'When the Rest Is Due')
                            ->description('Empty: from the payment terms, or the due date.'),
                        Field::table('planned_payments', 'planned_payment', 'Planned Payments')
                            ->description('For a rest paid in parts: each date and amount. Together they must be what is left to pay.'),
                        Field::link('free_goods_account_id', 'account', 'Account for Goods Given Free')->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id'])
                            ->description('What goods given free cost is booked here. Empty: with the cost of goods sold.'),
                    ] : []),
                    Field::table('payment_schedule', 'payment_schedule', 'Payment Schedule'),
                    Field::table('advances', 'credit_allocation', 'Advances and Credit Used')->readOnly()
                        ->description('Earlier payments and return credit taken off this invoice (Use advances and credit).'),
                    $kind === 'sales' ? Field::make('print_item_images', FieldType::Check, 'Show Item Images When Printed')->hidden()
                        ->description('Set from the Print dialog. When ticked, each line gets a small picture of its item on the print.') : null,
                    Field::make('remarks', FieldType::Text, 'Remarks'),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                ])))));
        }

        $registry->register('loyalty_program', fn () => DocTypeDefinition::make('loyalty_program', 'loyalty_programs')
            ->module('selling')->label('Loyalty Program')->titleField('program_name')->enabledField('is_enabled')
            ->companyScoped()->controller(LoyaltyProgramController::class)
            ->fields([
                Field::data('program_name', 'Program')->required()->inListView()->inSearch(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::make('amount_per_point', FieldType::Currency, 'Spend for 1 Point')->required()->inListView()
                    ->description('For example 10,000: every 10,000 spent (net, before taxes) earns 1 point.'),
                Field::make('point_value', FieldType::Currency, 'Value of 1 Point')->required()->inListView()->description('What a point is worth when spent, e.g. 100.'),
                Field::make('expiry_days', FieldType::Int, 'Points Expire After (Days)')->description('Empty: they never expire.'),
                Field::link('expense_account_id', 'account', 'Points Expense Account')->required()
                    ->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id'])->description('Points spent are charged here.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('sales_person', fn () => DocTypeDefinition::make('sales_person', 'sales_persons')
            ->module('selling')->label('Sales Person')->titleField('person_name')->enabledField('is_enabled')
            ->controller(SalesPersonController::class)
            ->fields([
                Field::data('person_name', 'Name')->required()->unique()->inListView()->inSearch(),
                Field::make('commission_rate', FieldType::Float, 'Commission (%)')->inListView()->description('Of the net sales (before taxes) on their invoices.'),
                Field::make('phone', FieldType::Phone, 'Phone')->length(40),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('referral_code', fn () => DocTypeDefinition::make('referral_code', 'referral_codes')
            ->module('selling')->label('Referral Code')->titleField('code')->enabledField('is_enabled')
            ->companyScoped()->controller(ReferralCodeController::class)
            ->fields([
                Field::data('code', 'Code')->required()->unique()->inListView()->inSearch()->description('What the customer says at the till, e.g. HAWRE10.'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::select('source_type', ['Customer', 'Person', 'Partner', 'Campaign'], 'Comes From')->required()->default('Person')->inListView()->inFilter(),
                Field::link('customer_id', 'customer', 'Customer')->inFilter()->description('When it comes from a customer.'),
                Field::data('source_name', 'Name')->inListView()->inSearch()->description('The person, partner or campaign, e.g. "Instagram October".'),
                Field::column('column_break_1'),
                Field::make('valid_from', FieldType::Date, 'Valid From'),
                Field::make('valid_upto', FieldType::Date, 'Valid Until'),
                Field::make('usage_limit', FieldType::Int, 'Usage Limit')->description('How many invoices may use it. Empty: no limit.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                Field::section('discount_section', 'Discount'),
                Field::select('discount_type', ['Percentage', 'Amount'], 'Discount')->required()->default('Percentage')
                    ->description('Off the whole invoice, after price lists, pricing rules and line discounts.'),
                Field::make('discount_value', FieldType::Float, 'Discount Value')->description('A % or an amount in the invoice\'s currency. Empty: no discount.'),
                Field::section('reward_section', 'Reward for the Code\'s Owner'),
                Field::select('reward_type', ['None', 'Product', 'Fixed Amount', 'Percent of Sales', 'Decided Later'], 'Reward')->required()->default('None'),
                Field::link('reward_item_id', 'item', 'Reward Product'),
                Field::make('reward_qty', FieldType::Float, 'Reward Quantity'),
                Field::make('reward_amount', FieldType::Currency, 'Reward Amount')->description('Per referred invoice, in the company\'s currency.'),
                Field::make('reward_percent', FieldType::Float, 'Reward (% of Sales)')->description('Of the invoice\'s net total, before taxes.'),
                Field::column('column_break_2'),
                Field::link('expense_account_id', 'account', 'Reward Expense Account')->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id']),
                Field::link('payable_account_id', 'account', 'Rewards Owed Account')->linkFilters(['is_group' => false, 'root_type' => 'Liability', 'company_id' => '$company_id'])
                    ->description('Money rewards are owed here until paid.'),
            ]));

        $registry->register('referral_reward', fn () => DocTypeDefinition::make('referral_reward', 'referral_rewards')
            ->module('selling')->label('Referral Reward')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('amount')->companyScoped()
            ->controller(ReferralRewardController::class)
            ->fields([
                Field::link('referral_code_id', 'referral_code', 'Referral Code')->readOnly()->inListView()->inFilter(),
                Field::data('sales_invoice', 'Invoice')->readOnly()->inListView()->inSearch(),
                Field::make('posting_date', FieldType::Date, 'Date')->readOnly()->inListView()->inFilter(),
                Field::data('reward_type', 'Reward')->length(30)->readOnly()->inListView(),
                Field::data('status')->length(20)->readOnly()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::make('amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
                Field::link('item_id', 'item', 'Product')->readOnly(),
                Field::make('qty', FieldType::Float, 'Quantity')->readOnly(),
                Field::make('settled_date', FieldType::Date, 'Paid / Given On')->readOnly(),
                Field::data('stock_entry', 'Stock Entry')->readOnly(),
                Field::link('company_id', 'company', 'Company')->readOnly()->inFilter(),
                Field::make('sales_invoice_id', FieldType::Int, 'Invoice ID')->readOnly()->hidden(),
            ]));

        $registry->register('pricing_rule', fn () => DocTypeDefinition::make('pricing_rule', 'pricing_rules')
            ->module('selling')->label('Pricing Rule')->titleField('title')->enabledField('is_enabled')
            ->companyScoped()->controller(PricingRuleController::class)
            ->fields([
                Field::data('title', 'Title')->required()->inListView()->inSearch()->description('For example "Buy 2 get 1 free" or "10% off Bosch this week".'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::select('applies_to', ['Selling', 'Buying'], 'Applies To')->required()->default('Selling')->inListView()->inFilter(),
                Field::select('apply_on', ['Item', 'Brand', 'Item Group', 'All Items'], 'Apply On')->required()->default('Item')->inListView()->inFilter(),
                Field::link('item_id', 'item', 'Item')->inFilter()->description('Apply On Item. A template item covers all its variants.'),
                Field::link('brand_id', 'brand', 'Brand')->inFilter(),
                Field::link('item_group_id', 'item_group', 'Item Group')->inFilter()->description('Includes the groups inside it.'),
                Field::column('column_break_1'),
                Field::link('customer_id', 'customer', 'Only for Customer'),
                Field::link('customer_group_id', 'customer_group', 'Only for Customer Group'),
                Field::link('territory_id', 'territory', 'Only for Territory')->inFilter()->description('Includes the zones inside it.'),
                Field::link('supplier_id', 'supplier', 'Only for Supplier'),
                Field::make('valid_from', FieldType::Date, 'Valid From')->inListView()->inFilter(),
                Field::make('valid_upto', FieldType::Date, 'Valid Until')->inListView()->inFilter(),
                Field::make('min_qty', FieldType::Float, 'Minimum Quantity')->description('On one line, in the stock unit. For free items: buy this many.'),
                Field::make('priority', FieldType::Int, 'Priority')->default('0')->description('When several rules fit, the highest priority wins; then the most specific (item, brand, group, all).'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                Field::section('give_section', 'What the Rule Gives'),
                Field::select('rule_type', ['Discount %', 'Discount Amount', 'Fixed Rate', 'Free Item'], 'Rule')->required()->default('Discount %')->inListView(),
                Field::make('discount_percentage', FieldType::Float, 'Discount (%)'),
                Field::make('discount_amount', FieldType::Currency, 'Discount Amount')->description('Off each stock unit, in the price list\'s currency. A set of 6 gets it six times.'),
                Field::make('fixed_rate', FieldType::Currency, 'Fixed Rate')->description('The price per stock unit, in the price list\'s currency. A set of 6 costs six times this, unless its own price is lower.'),
                Field::column('column_break_2'),
                Field::link('free_item_id', 'item', 'Free Item')->description('Empty: the same item.'),
                Field::make('free_qty', FieldType::Float, 'Free Quantity')->description('For example buy 2 (minimum quantity) get 1 free.'),
                Field::make('repeat_free', FieldType::Check, 'Repeat')->default('1')->description('Buy 4 gets 2 free, buy 6 gets 3 … Off: once per line.'),
            ]));

        $registry->register('payment_entry_line', fn () => DocTypeDefinition::make('payment_entry_line', 'payment_entry_lines')
            ->module('accounting')->label('Payment Line')->child()
            ->fields([
                Field::link('payment_method_id', 'payment_method', 'Payment Method')->inListView()->linkFilters(['company_id' => '$company_id'])
                    ->description('Empty, when a customer pays: their territory\'s cash payment method.'),
                Field::make('amount', FieldType::Currency, 'Amount')->required()->inListView()->description('In the payment method\'s currency.'),
                Field::link('currency_id', 'currency', 'Currency')->readOnly()->inListView(),
                Field::make('exchange_rate', FieldType::Float, 'Exchange Rate')->inListView()->description('Empty: your rate for the day.'),
                Field::make('base_amount', FieldType::Currency, 'Amount (Company Currency)')->readOnly()->inListView(),
                Field::make('fee', FieldType::Currency, 'Transfer Fee')->inListView()
                    ->description('What the exchange office or bank charges for this transfer, in the same currency. It comes out of the method\'s account into its fee account.'),
                Field::make('base_fee', FieldType::Currency, 'Fee (Company Currency)')->readOnly(),
                Field::data('cheque_no', 'Cheque No.')->inListView()->description('Paid by cheque: its number. It waits as a cheque until it clears.'),
                Field::make('cheque_date', FieldType::Date, 'Cheque Date')->inListView()->description('The date written on the cheque; empty: the payment date.'),
                Field::data('cheque_bank', 'Bank')->description('The bank the cheque is drawn on.'),
            ]));

        $registry->register('cheque', fn () => DocTypeDefinition::make('cheque', 'cheques')
            ->module('accounting')->label('Cheque')->naming(NamingRule::Series)->titleField('cheque_no')
            ->dateField('cheque_date')->totalField('amount')->companyScoped()
            ->controller(ChequeController::class)
            ->fields([
                Field::select('direction', ['Received', 'Issued'], 'Direction')->readOnly()->inListView()->inFilter(),
                Field::data('cheque_no', 'Cheque No.')->readOnly()->inListView()->inSearch(),
                Field::make('cheque_date', FieldType::Date, 'Cheque Date')->readOnly()->inListView()->inFilter(),
                Field::data('cheque_bank', 'Bank')->readOnly(),
                Field::link('customer_id', 'customer', 'Customer')->readOnly()->inListView()->inFilter(),
                Field::link('supplier_id', 'supplier', 'Supplier')->readOnly()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::make('amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
                Field::data('status')->length(20)->readOnly()->inListView()->inFilter(),
                Field::make('cleared_date', FieldType::Date, 'Cleared On')->readOnly(),
                Field::link('payment_entry_id', 'payment_entry', 'Payment')->readOnly(),
                Field::link('payment_method_id', 'payment_method', 'Bank Account')->readOnly()->description('Where the cheque clears.'),
                Field::link('company_id', 'company', 'Company')->readOnly()->inFilter(),
                Field::make('payment_line_id', FieldType::Int, 'Payment Line')->readOnly()->hidden(),
            ]));

        $registry->register('payment_entry_reference', fn () => DocTypeDefinition::make('payment_entry_reference', 'payment_entry_references')
            ->module('accounting')->label('Payment Allocation')->child()
            ->fields([
                Field::data('reference_name', 'Invoice')->required()->inListView()
                    ->description('Choose one of the customer\'s (or supplier\'s) unpaid invoices, or type its number, e.g. ACC-SINV-2026-00001.'),
                Field::make('invoice_total', FieldType::Currency, 'Invoice Total')->readOnly()->inListView(),
                Field::link('currency_id', 'currency', 'Currency')->readOnly()->inListView(),
                Field::make('outstanding', FieldType::Currency, 'Outstanding')->readOnly()->inListView(),
                Field::make('allocated_amount', FieldType::Currency, 'Allocated')->inListView()
                    ->description('In the invoice\'s currency. Empty: as much as the payment covers, oldest first.'),
                Field::make('invoice_rate', FieldType::Float, 'Invoice Rate')->readOnly(),
                Field::make('base_allocated', FieldType::Currency, 'Allocated (Company Currency)')->readOnly(),
                Field::data('reference_type', 'Invoice Type')->length(64)->readOnly(),
                Field::make('reference_id', FieldType::Int, 'Invoice ID')->readOnly(),
            ]));

        // "Give Discount" on a submitted sales invoice (Hunar, 2026-12-16, as on NLD): what the customer owes drops, the invoice stays.
        $registry->register('invoice_discount', fn () => DocTypeDefinition::make('invoice_discount', 'invoice_discounts')
            ->module('accounting')->label('Invoice Discount')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('amount')->companyScoped()->submittable()
            ->controller(InvoiceDiscountController::class)
            ->fields([
                Field::link('sales_invoice_id', 'sales_invoice', 'Sales Invoice')->required()->inListView()->inFilter()
                    ->description('Use "Give Discount" on the invoice; it fills in the rest.'),
                Field::link('customer_id', 'customer', 'Customer')->readOnly()->inListView()->inFilter()->description('The invoice\'s customer.'),
                Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->readOnly()->inFilter(),
                Field::column('column_break_1'),
                Field::make('amount', FieldType::Currency, 'Discount Amount')->required()->inListView()->description('In the invoice\'s currency; no more than it still owes.'),
                Field::link('discount_account_id', 'account', 'Discount Account')->required()->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Empty: the territory\'s discount account.'),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::link('currency_id', 'currency', 'Currency')->readOnly()->hidden(),
                Field::make('conversion_rate', FieldType::Float, 'Exchange Rate')->readOnly()->hidden(),
                Field::make('base_amount', FieldType::Currency, 'Amount (company currency)')->readOnly(),
                Field::make('remarks', FieldType::Text, 'Reason / Remark'),
            ]));

        // Moving what customers owe to another receivable account (Hunar, 2026-12-24), e.g. to a shop's own Debtors account.
        $registry->register('customer_balance_transfer_customer', fn () => DocTypeDefinition::make('customer_balance_transfer_customer', 'customer_balance_transfer_customers')
            ->module('accounting')->label('Customer Balance')->child()
            ->fields([
                Field::link('customer_id', 'customer', 'Customer')->required()->inListView(),
                Field::make('amount', FieldType::Currency, 'Balance')->readOnly()->inListView()
                    ->description('What the customer owes in the From account on the date, in the company\'s currency. Negative: the customer has credit.'),
                Field::make('amount_in_account_currency', FieldType::Currency, 'Balance (account currency)')->readOnly(),
            ]));

        $registry->register('customer_balance_transfer_document', fn () => DocTypeDefinition::make('customer_balance_transfer_document', 'customer_balance_transfer_documents')
            ->module('accounting')->label('Moved Document')->child()
            ->fields([
                Field::data('document_name', 'Document')->readOnly()->inListView(),
                Field::link('customer_id', 'customer', 'Customer')->readOnly()->inListView(),
                Field::make('outstanding', FieldType::Currency, 'Outstanding')->readOnly()->inListView(),
                Field::data('document_type', 'Document Type')->length(64)->readOnly(),
                Field::make('document_id', FieldType::Int, 'Document ID')->readOnly(),
            ]));

        $registry->register('customer_balance_transfer', fn () => DocTypeDefinition::make('customer_balance_transfer', 'customer_balance_transfers')
            ->module('accounting')->label('Customer Balance Transfer')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('total_amount')->companyScoped()->submittable()
            ->controller(CustomerBalanceTransferController::class)
            ->fields([
                Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::link('from_account_id', 'account', 'From Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'root_type' => 'Asset', 'company_id' => '$company_id'])
                    ->description('Where the customers\' balances are now, e.g. Accounts Receivable.'),
                Field::link('to_account_id', 'account', 'To Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'root_type' => 'Asset', 'company_id' => '$company_id'])
                    ->description('Where they go, e.g. Newroz Debtors. Move the customers first: their receivable account must already be this one (set their territory, or the Accounts row on the customer).'),
                Field::column('column_break_1'),
                Field::link('territory_id', 'territory', 'Only for Territory')->inFilter()->description('Fills in only customers in this territory and its zones. Empty: all.'),
                Field::link('customer_id', 'customer', 'Only for Customer')->inFilter()->description('Fills in only this customer.'),
                Field::make('total_amount', FieldType::Currency, 'Total Moved')->readOnly()->inListView(),
                Field::make('remarks', FieldType::Text, 'Remark'),
                Field::section('customers_section', 'Customers'),
                Field::table('customers', 'customer_balance_transfer_customer', 'Customers')
                    ->description('Leave it empty and save: it fills in every customer with a balance in the From account whose receivable account is now the To account. Remove a row to leave a customer out.'),
                Field::table('documents', 'customer_balance_transfer_document', 'Documents Moved')->readOnly()
                    ->description('Filled in on submit: the customers\' invoices and returns that were kept in the From account. They are kept in the To account from now on, so payments, returns and discounts on them post there.'),
            ]));

        // What a customer owes, raised or lowered without an invoice (a client, through Aga, 2026-12-30).
        $registry->register('customer_adjustment', fn () => DocTypeDefinition::make('customer_adjustment', 'customer_adjustments')
            ->module('accounting')->label('Customer Adjustment')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('amount')->companyScoped()->submittable()
            ->controller(CustomerAdjustmentController::class)
            ->fields([
                Field::link('customer_id', 'customer', 'Customer')->required()->inListView()->inFilter(),
                Field::select('direction', CustomerAdjustmentController::DIRECTIONS, 'Change')->required()->inListView()->inFilter()
                    ->description('They Owe More: adds to their debt, e.g. an old balance from before Zanix. They Owe Less: takes off it, e.g. a debt you forgive.'),
                Field::make('amount', FieldType::Currency, 'Amount')->required()->inListView()->description('In the company\'s currency. For money the customer paid, make a Payment instead.'),
                Field::select('reason', CustomerAdjustmentController::REASONS, 'Reason')->required()->inListView()->inFilter(),
                Field::make('remarks', FieldType::Text, 'Remark')->description('Shown on the customer\'s statement. Required for Correction and Other.'),
                Field::column('column_break_1'),
                Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::link('account_id', 'account', 'Account')->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Where the other side goes: an income, expense or equity account. Empty: the one last used for this reason.'),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('balance_before', FieldType::Currency, 'Balance Before')->readOnly()->description('What the customer owed; a minus is their credit.'),
                Field::make('balance_after', FieldType::Currency, 'Balance After')->readOnly(),
                Field::make('outstanding_amount', FieldType::Currency, 'Still Owed')->readOnly()->description('They Owe More: what of it isn\'t settled yet.'),
                Field::make('credit_used', FieldType::Currency, 'Used on Invoices')->readOnly()->description('They Owe Less: what of it was taken off their invoices, oldest first.'),
                Field::link('receivable_account_id', 'account', 'Receivable Account')->readOnly()->hidden(),
                Field::section('advances_section', 'Advances and Credit Used'),
                Field::table('advances', 'credit_allocation', 'Advances and Credit Used')->readOnly(),
            ]));

        // Customer visits from the field app (Hunar, 2026-12-28): check in at the customer, check out with what came of it.
        $registry->register('customer_visit', fn () => DocTypeDefinition::make('customer_visit', 'customer_visits')
            ->module('selling')->label('Customer Visit')->naming(NamingRule::Series)->companyScoped()
            ->controller(CustomerVisitController::class)
            ->fields([
                Field::link('customer_id', 'customer', 'Customer')->required()->inListView()->inFilter(),
                Field::data('rep', 'Rep')->readOnly()->inListView()->inFilter()->description('Who checked in.'),
                Field::make('checkin_at', FieldType::Datetime, 'Checked In')->readOnly()->inListView()->indexed(),
                Field::make('checkout_at', FieldType::Datetime, 'Checked Out')->inListView()->indexed()->description('Empty while the rep is still there. Checking out stamps the time; it can\'t be changed after.'),
                Field::select('outcome', CustomerVisitController::OUTCOMES, 'Outcome')->inListView()->inFilter(),
                Field::make('reason', FieldType::Text, 'Reason')->description('Why there was no order, or why the check-in failed.'),
                Field::column('column_break_1'),
                Field::link('company_id', 'company', 'Company')->readOnly()->inFilter(),
                Field::make('is_failed', FieldType::Check, 'Failed Visit')->inFilter()
                    ->description('The rep was there but couldn\'t check in, usually because they were too far from the saved location.'),
                Field::make('checkin_lat', FieldType::Float, 'Latitude')->description('Where the rep checked in; sent by the field app and never changed.'),
                Field::make('checkin_lng', FieldType::Float, 'Longitude'),
                Field::make('distance', FieldType::Float, 'Distance (m)')->readOnly()->description('From the customer\'s saved location.'),
                Field::make('saved_location', FieldType::Check, 'Saved the Customer\'s Location')->readOnly()
                    ->description('The customer had no location, so this check-in saved it.'),
                Field::make('rep_id', FieldType::Int, 'Rep (User)')->readOnly()->hidden()->indexed(),
            ]));

        $registry->register('payment_entry', fn () => DocTypeDefinition::make('payment_entry', 'payment_entries')
            ->module('accounting')->label('Payment')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('total_paid')->companyScoped()->submittable()
            ->controller(PaymentEntryController::class)
            ->fields([
                Field::select('payment_type', ['Receive', 'Pay'], 'Type')->required()->default('Receive')->inListView()->inFilter()
                    ->description('Receive: money from a customer. Pay: money to a supplier.'),
                Field::link('customer_id', 'customer', 'Customer')->inListView()->inFilter(),
                Field::link('supplier_id', 'supplier', 'Supplier')->inListView()->inFilter(),
                Field::make('party_outstanding', FieldType::Currency, 'Outstanding Balance')->readOnly()
                    ->description('What the customer (or supplier) still owes on their invoices and balance adjustments, in the company\'s currency, before this payment.'),
                Field::make('open_invoices', FieldType::Int, 'Open Invoices')->readOnly()->description('How many of their invoices are unpaid or partly paid.'),
                Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::column('column_break_1'),
                Field::data('reference_no', 'Reference No.')->inSearch()->description('Cheque, transfer or receipt number.'),
                Field::make('reference_date', FieldType::Date, 'Reference Date'),
                Field::make('withholding_amount', FieldType::Currency, 'Tax Withheld by Customer')
                    ->description('When the customer pays less because they withheld tax (in the company\'s currency). Counts towards the invoices.'),
                Field::section('money_section', 'Money'),
                Field::table('lines', 'payment_entry_line', 'Money')->required()
                    ->description('One row per method and currency, e.g. $100 in cash and 50,000 IQD by FIB.'),
                Field::section('allocation_section', 'Invoices'),
                Field::table('references', 'payment_entry_reference', 'Invoices')
                    ->description('What this payment settles. Whatever is left stays on their account as credit, to use on invoices later.'),
                Field::section('totals_section', 'Totals'),
                Field::make('total_paid', FieldType::Currency, 'Received / Paid')->readOnly()->inListView()->description('All the money on this payment, in the company\'s currency.'),
                Field::make('total_allocated', FieldType::Currency, 'Allocated')->readOnly(),
                Field::column('column_break_2'),
                Field::make('unallocated_amount', FieldType::Currency, 'Unallocated')->readOnly()
                    ->description('Stays as the customer\'s (or supplier\'s) credit. Use it on invoices later with "Allocate credit to invoices".'),
                Field::make('exchange_difference', FieldType::Currency, 'Exchange Difference')->readOnly(),
                Field::make('total_fees', FieldType::Currency, 'Transfer Fees')->readOnly(),
                Field::data('paid_with', 'Made From')->readOnly()->description('Made by "Paid Now" on this invoice, or by the deposit of this order; cancelling that cancels this.'),
                Field::make('refund_of_id', FieldType::Int, 'Gives Back Payment')->hidden(),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));

        foreach (['quotation' => ['Quotation', 'quotation_items', QuotationController::class],
            'sales_order' => ['Sales Order', 'sales_order_items', SalesOrderController::class],
            'delivery_note' => ['Delivery Note', 'delivery_note_items', DeliveryNoteController::class]] as $name => [$label, $rows, $controller]) {
            $registry->register("{$name}_item", fn () => DocTypeDefinition::make("{$name}_item", $rows)
                ->module('selling')->label($label.' Item')->child()
                ->fields(array_values(array_filter([
                    Field::link('item_id', 'item', 'Item')->required()->inListView()->linkFilters(['has_variants' => false, 'is_enabled' => true]),
                    Field::data('item_name', 'Item Name')->readOnly(),
                    Field::make('qty', FieldType::Float, 'Qty')->required()->inListView(),
                    Field::link('uom_id', 'uom', 'Unit')->inListView(),
                    Field::make('discount_percentage', FieldType::Float, 'Discount (%)')->inListView(),
                    Field::make('discount_amount', FieldType::Currency, 'Discount Amount')->inListView()->description('An amount off the row\'s total. Use this or the percentage.'),
                    Field::make('rate', FieldType::Currency, 'Rate')->inListView(),
                    Field::make('amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
                    ...($name !== 'delivery_note' ? [
                        Field::make('free_qty', FieldType::Float, 'Free Quantity')->description('Given free on top of the quantity sold: it isn\'t charged.'),
                        Field::link('free_uom_id', 'uom', 'Unit of the Free Quantity')->description('Empty: the line\'s unit.'),
                        Field::make('is_given_free', FieldType::Check, 'Made From a Free Quantity')->readOnly()->hidden(),
                    ] : []),
                    $name !== 'quotation' ? Field::link('warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'is_damaged' => false, 'company_id' => '$company_id']) : null,
                    $name === 'delivery_note' ? Field::link('batch_id', 'batch', 'Batch')->linkFilters(['item_id' => '$item_id']) : null,
                    $name === 'delivery_note' ? Field::make('serial_nos', FieldType::Text, 'Serial Numbers') : null,
                    ...($name === 'delivery_note' ? [
                        Field::make('came_back_qty', FieldType::Float, 'Came Back')->readOnly()->description('What the customer didn\'t take. It went back to stock and isn\'t invoiced.'),
                        Field::make('came_back_serials', FieldType::Text, 'Serial Numbers That Came Back')->readOnly()->hidden(),
                    ] : []),
                    Field::make('price_list_rate', FieldType::Currency, 'Price List Rate')->readOnly(),
                    Field::make('conversion_factor', FieldType::Float, 'Conversion Factor')->readOnly(),
                    Field::make('stock_qty', FieldType::Float, 'Quantity in Stock Unit')->readOnly(),
                    Field::make('net_amount', FieldType::Currency, 'Net Amount')->readOnly(),
                    Field::make('is_free_item', FieldType::Check, 'Free')->readOnly()->inListView(),
                    Field::link('pricing_rule_id', 'pricing_rule', 'Pricing Rule')->readOnly(),
                    Field::make('rule_discount', FieldType::Float, 'Rule Discount (%)')->readOnly()->hidden(),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                    $name === 'sales_order' ? Field::make('delivered_qty', FieldType::Float, 'Delivered')->readOnly() : null,
                    $name !== 'quotation' ? Field::make('billed_qty', FieldType::Float, 'Billed')->readOnly() : null,
                    $name === 'sales_order' ? Field::make('quotation_detail_id', FieldType::Int, 'Quotation Line')->hidden() : null,
                    $name === 'delivery_note' ? Field::make('so_detail_id', FieldType::Int, 'Sales Order Line')->hidden() : null,
                    $name === 'delivery_note' ? Field::link('expense_account_id', 'account', 'Cost of Goods Account')->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id'])
                        ->description('Empty: the territory\'s, or the company\'s.') : null,
                ]))));

            $registry->register($name, fn () => DocTypeDefinition::make($name, $name.'s')
                ->module('selling')->label($label)->naming(NamingRule::Series)
                ->dateField('posting_date')->totalField('grand_total')->companyScoped()->submittable()
                ->controller($controller)
                ->fields(array_values(array_filter([
                    // An offer can go to someone who isn't a customer yet: they become one when they say yes.
                    $name === 'quotation' ? Field::link('customer_id', 'customer', 'Customer')->inListView()->inFilter()
                        : Field::link('customer_id', 'customer', 'Customer')->required()->inListView()->inFilter(),
                    ...($name === 'quotation' ? [
                        Field::data('new_customer_name', 'New Customer')->inSearch()->description('Someone who isn\'t a customer yet. Zanix adds them as a customer when they say yes.'),
                        Field::make('new_customer_phone', FieldType::Phone, 'New Customer\'s Phone')->length(40)->inSearch(),
                    ] : []),
                    Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                    ...($name === 'delivery_note' ? [
                        Field::link('sales_order_id', 'sales_order', 'For Order')->linkFilters(['customer_id' => '$customer_id'])->description('The order these goods are for. Empty: no order.'),
                        Field::link('delivery_van_id', 'warehouse', 'Who Delivers?')->linkFilters(['is_van' => true, 'is_group' => false, 'company_id' => '$company_id'])
                            ->description('The sales van that takes the goods to the customer. Empty: the customer collects.'),
                        Field::data('received_by', 'Received By')->readOnly(),
                        Field::make('received_on', FieldType::Date, 'Received On')->readOnly(),
                    ] : []),
                    ...($name === 'quotation' ? [
                        Field::select('valid_for', QuotationController::VALID_FOR, 'Good For')->length(20)->description('How long the offer is good for, from its date.'),
                        Field::make('valid_till', FieldType::Date, 'Valid Till')->inListView(),
                    ] : []),
                    ...($name === 'sales_order' ? [
                        Field::select('deliver_in', SalesOrderController::DELIVER_IN, 'Deliver In')->length(20)->description('When the customer wants the goods, from the order\'s date.'),
                        Field::make('delivery_date', FieldType::Date, 'Delivery Date')->inListView()->inFilter(),
                    ] : []),
                    Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                    Field::link('territory_id', 'territory', 'Territory')->inFilter()->fetchFrom('customer_id.territory_id')->readOnly()->description('The customer\'s territory.'),
                    Field::column('column_break_1'),
                    Field::link('currency_id', 'currency', 'Currency')->description('Empty: the price list\'s currency.'),
                    Field::make('conversion_rate', FieldType::Float, 'Exchange Rate'),
                    Field::link('price_list_id', 'price_list', 'Price List')->linkFilters(['selling' => true]),
                    Field::link('tax_template_id', 'tax_template', 'Taxes')->linkFilters(['tax_type' => 'Sales', 'company_id' => '$company_id']),
                    $name !== 'quotation' ? Field::link('set_warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'is_damaged' => false, 'company_id' => '$company_id'])->description('For rows that leave it empty.') : null,
                    Field::section('items_section', 'Items'),
                    Field::table('items', "{$name}_item", 'Items')->required(),
                    Field::make('total', FieldType::Currency, 'Total')->readOnly(),
                    Field::make('additional_discount_percentage', FieldType::Float, 'Discount (%)')->description('Off the whole document, before taxes. Empty: the territory\'s usual discount.'),
                    Field::make('discount_amount', FieldType::Currency, 'Discount Amount')->description('Instead of a %: an amount off the whole document.'),
                    ...($name !== 'delivery_note' ? [
                        Field::data('referral_code', 'Referral Code')->description($name === 'quotation' ? 'A code the customer gave (from a person, partner or campaign). Its discount comes off the whole quotation.'
                            : 'A code the customer gave (from a person, partner or campaign). Its discount comes off the whole order.'),
                        Field::link('referral_code_id', 'referral_code', 'Referral')->readOnly()->hidden(),
                        Field::make('referral_discount', FieldType::Currency, 'Referral Discount')->readOnly(),
                    ] : []),
                    Field::section('taxes_section', 'Taxes'),
                    Field::table('taxes', 'invoice_tax', 'Taxes'),
                    Field::section('totals_section', 'Totals'),
                    Field::make('net_total', FieldType::Currency, 'Net Total')->readOnly(),
                    Field::make('total_taxes', FieldType::Currency, 'Total Taxes')->readOnly(),
                    Field::make('grand_total', FieldType::Currency, 'Grand Total')->readOnly()->inListView(),
                    Field::column('column_break_2'),
                    Field::data('status')->length(30)->readOnly()->inListView()->inFilter(),
                    ...($name === 'quotation' ? [
                        Field::select('refused_reason', QuotationController::REASONS, 'Why They Refused')->length(60)->readOnly()->inFilter(),
                    ] : []),
                    $name !== 'delivery_note' ? Field::link('sales_person_id', 'sales_person', 'Sales Person')->inFilter()->description('Empty: the customer\'s usual salesperson.') : null,
                    $name === 'sales_order' ? Field::make('per_delivered', FieldType::Float, 'Delivered (%)')->readOnly()->inListView() : null,
                    $name !== 'quotation' ? Field::make('per_billed', FieldType::Float, 'Billed (%)')->readOnly()->inListView() : null,
                    Field::make('base_grand_total', FieldType::Currency, 'Grand Total (Company Currency)')->readOnly(),
                    Field::make('total_qty', FieldType::Float, 'Total Quantity')->readOnly(),
                    Field::make('print_item_images', FieldType::Check, 'Show Item Images When Printed')->hidden()
                        ->description('Set from the Print dialog. When ticked, each line gets a small picture of its item on the print.'),
                    Field::make('remarks', FieldType::Text, 'Remarks'),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                    ...($name === 'sales_order' ? [
                        Field::section('deposit_section', 'Order Deposit'),
                        Field::link('paid_now_method_id', 'payment_method', 'Deposit Paid With')->linkFilters(['company_id' => '$company_id', 'is_enabled' => true])
                            ->description('How the customer paid the deposit. It is recorded when you submit the order.'),
                        Field::make('paid_now_amount', FieldType::Currency, 'Deposit Amount')->description('Part of the price, paid before the goods arrive. It stays as the customer\'s credit and comes off the order\'s invoice.'),
                        Field::select('closed_reason', SalesOrderController::REASONS, 'Why It Was Closed')->length(60)->readOnly()->inFilter(),
                        Field::data('closed_deposit', 'Deposit When Closed')->length(20)->readOnly()->hidden(),
                    ] : []),
                    // A discount over the role's limit (and, on an order, a sale over the credit limit) needs a manager (spec §6.3).
                    ...($name !== 'delivery_note' ? [
                        Field::section('approval_section', 'Manager Approval'),
                        Field::make('approval_pin', FieldType::Password, 'Manager PIN')
                            ->description($name === 'sales_order'
                                ? 'When a discount is above your limit, or the customer goes over their credit limit, a manager types their approval PIN here.'
                                : 'When a discount is above your limit, a manager types their approval PIN here.'),
                        Field::data('approved_by', 'Approved By')->readOnly(),
                        Field::make('approved_by_id', FieldType::Int, 'Approved By (User)')->readOnly()->hidden(),
                        Field::data('approved_for', 'Approved For')->length(64)->readOnly()->hidden(),
                    ] : []),
                ]))));
        }

        $registry->register('purchase_request_item', fn () => DocTypeDefinition::make('purchase_request_item', 'purchase_request_items')
            ->module('buying')->label('Purchase Request Item')->child()
            ->fields([
                Field::link('item_id', 'item', 'Item')->required()->inListView()->linkFilters(['has_variants' => false, 'is_enabled' => true]),
                Field::data('item_name', 'Item Name')->readOnly(),
                Field::make('qty', FieldType::Float, 'Qty')->required()->inListView(),
                Field::link('uom_id', 'uom', 'Unit')->inListView(),
                Field::link('warehouse_id', 'warehouse', 'For Warehouse')->inListView()->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('ordered_qty', FieldType::Float, 'Ordered')->readOnly()->inListView(),
            ]));

        $registry->register('purchase_request', fn () => DocTypeDefinition::make('purchase_request', 'purchase_requests')
            ->module('buying')->label('Purchase Request')->naming(NamingRule::Series)->dateField('posting_date')->companyScoped()->submittable()
            ->controller(PurchaseRequestController::class)
            ->fields([
                Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::make('required_by', FieldType::Date, 'Required By')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::column('column_break_1'),
                Field::link('set_warehouse_id', 'warehouse', 'For Warehouse')->linkFilters(['is_group' => false, 'company_id' => '$company_id'])->description('For rows that leave it empty.'),
                Field::data('status')->length(30)->readOnly()->inListView()->inFilter(),
                Field::make('per_ordered', FieldType::Float, 'Ordered (%)')->readOnly()->inListView(),
                Field::section('items_section', 'Items'),
                Field::table('items', 'purchase_request_item', 'Items')->required()->description('What is needed; the buyer chooses the supplier and price on the order.'),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));

        foreach (['purchase_order' => ['Purchase Order', PurchaseOrderController::class], 'purchase_receipt' => ['Purchase Receipt', PurchaseReceiptController::class]] as $name => [$label, $controller]) {
            $registry->register("{$name}_item", fn () => DocTypeDefinition::make("{$name}_item", "{$name}_items")
                ->module('buying')->label($label.' Item')->child()
                ->fields(array_values(array_filter([
                    Field::link('item_id', 'item', 'Item')->required()->inListView()->linkFilters(['has_variants' => false, 'is_enabled' => true]),
                    Field::data('item_name', 'Item Name')->readOnly(),
                    Field::make('qty', FieldType::Float, 'Qty')->required()->inListView(),
                    Field::link('uom_id', 'uom', 'Unit')->inListView(),
                    Field::make('discount_percentage', FieldType::Float, 'Discount (%)')->inListView(),
                    Field::make('discount_amount', FieldType::Currency, 'Discount Amount')->inListView()->description('An amount off the row\'s total. Use this or the percentage.'),
                    Field::make('rate', FieldType::Currency, 'Rate')->inListView(),
                    Field::make('amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
                    Field::link('warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                    $name === 'purchase_receipt' ? Field::link('batch_id', 'batch', 'Batch')->linkFilters(['item_id' => '$item_id']) : null,
                    $name === 'purchase_receipt' ? Field::make('serial_nos', FieldType::Text, 'Serial Numbers') : null,
                    Field::make('price_list_rate', FieldType::Currency, 'Price List Rate')->readOnly(),
                    Field::make('conversion_factor', FieldType::Float, 'Conversion Factor')->readOnly(),
                    Field::make('stock_qty', FieldType::Float, 'Quantity in Stock Unit')->readOnly(),
                    Field::make('net_amount', FieldType::Currency, 'Net Amount')->readOnly(),
                    Field::make('is_free_item', FieldType::Check, 'Free')->readOnly()->inListView(),
                    Field::link('pricing_rule_id', 'pricing_rule', 'Pricing Rule')->readOnly(),
                    Field::make('rule_discount', FieldType::Float, 'Rule Discount (%)')->readOnly()->hidden(),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                    $name === 'purchase_order' ? Field::make('received_qty', FieldType::Float, 'Received')->readOnly() : null,
                    Field::make('billed_qty', FieldType::Float, 'Billed')->readOnly(),
                    $name === 'purchase_order' ? Field::make('mr_detail_id', FieldType::Int, 'Purchase Request Line')->hidden() : null,
                    $name === 'purchase_receipt' ? Field::make('po_detail_id', FieldType::Int, 'Purchase Order Line')->hidden() : null,
                    $name === 'purchase_receipt' ? Field::make('base_net_amount', FieldType::Currency, 'Booked Value')->readOnly() : null,
                ]))));

            $registry->register($name, fn () => DocTypeDefinition::make($name, $name.'s')
                ->module('buying')->label($label)->naming(NamingRule::Series)
                ->dateField('posting_date')->totalField('grand_total')->companyScoped()->submittable()
                ->controller($controller)
                ->fields(array_values(array_filter([
                    Field::link('supplier_id', 'supplier', 'Supplier')->required()->inListView()->inFilter(),
                    Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                    $name === 'purchase_order' ? Field::make('schedule_date', FieldType::Date, 'Expected By')->inListView()->inFilter() : null,
                    Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                    Field::column('column_break_1'),
                    Field::link('currency_id', 'currency', 'Currency')->description('Empty: the price list\'s currency.'),
                    Field::make('conversion_rate', FieldType::Float, 'Exchange Rate'),
                    Field::link('price_list_id', 'price_list', 'Price List')->linkFilters(['buying' => true]),
                    Field::link('tax_template_id', 'tax_template', 'Taxes')->linkFilters(['tax_type' => 'Purchase', 'company_id' => '$company_id']),
                    Field::link('set_warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'company_id' => '$company_id'])->description('For rows that leave it empty.'),
                    Field::section('items_section', 'Items'),
                    Field::table('items', "{$name}_item", 'Items')->required(),
                    Field::make('total', FieldType::Currency, 'Total')->readOnly(),
                    Field::section('taxes_section', 'Taxes'),
                    Field::table('taxes', 'invoice_tax', 'Taxes'),
                    Field::section('totals_section', 'Totals'),
                    Field::make('net_total', FieldType::Currency, 'Net Total')->readOnly(),
                    Field::make('total_taxes', FieldType::Currency, 'Total Taxes')->readOnly(),
                    Field::make('grand_total', FieldType::Currency, 'Grand Total')->readOnly()->inListView(),
                    Field::column('column_break_2'),
                    Field::data('status')->length(30)->readOnly()->inListView()->inFilter(),
                    $name === 'purchase_order' ? Field::make('per_received', FieldType::Float, 'Received (%)')->readOnly()->inListView() : null,
                    Field::make('per_billed', FieldType::Float, 'Billed (%)')->readOnly()->inListView(),
                    Field::make('base_grand_total', FieldType::Currency, 'Grand Total (Company Currency)')->readOnly(),
                    Field::make('total_qty', FieldType::Float, 'Total Quantity')->readOnly(),
                    Field::make('remarks', FieldType::Text, 'Remarks'),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                ]))));
        }

        foreach (['sales' => ['customer_id', 'customer', 'Customer', SalesReturnController::class, 'selling', 'sales_invoice'],
            'purchase' => ['supplier_id', 'supplier', 'Supplier', PurchaseReturnController::class, 'buying', 'purchase_invoice']] as $kind => [$party, $partyType, $partyLabel, $controller, $module, $invoice]) {
            $registry->register("{$kind}_return_item", fn () => DocTypeDefinition::make("{$kind}_return_item", "{$kind}_return_items")
                ->module($module)->label(ucfirst($kind).' Return Item')->child()
                ->fields([
                    Field::link('item_id', 'item', 'Item')->required()->inListView(),
                    Field::data('item_name', 'Item Name')->readOnly(),
                    Field::make('qty', FieldType::Float, 'Quantity Returned')->required()->inListView(),
                    Field::link('uom_id', 'uom', 'Unit')->inListView(),
                    Field::make('rate', FieldType::Currency, 'Rate')->inListView()->description('The price on the invoice.'),
                    Field::make('amount', FieldType::Currency, 'Amount')->readOnly()->inListView(),
                    Field::link('warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                    Field::link('batch_id', 'batch', 'Batch')->linkFilters(['item_id' => '$item_id']),
                    Field::make('serial_nos', FieldType::Text, 'Serial Numbers'),
                    ...($kind === 'sales' ? [
                        Field::make('damaged_qty', FieldType::Float, 'Damaged')->description('How many of them are damaged, when only some are.'),
                        Field::make('is_kept', FieldType::Check, 'Free, Kept and Paid For')->default('0')
                            ->description('Free goods of the invoice the customer keeps and pays for: their price is taken off the return.'),
                    ] : []),
                    Field::make('discount_percentage', FieldType::Float, 'Discount (%)')->readOnly(),
                    Field::make('price_list_rate', FieldType::Currency, 'Price List Rate')->readOnly(),
                    Field::make('conversion_factor', FieldType::Float, 'Conversion Factor')->readOnly(),
                    Field::make('stock_qty', FieldType::Float, 'Quantity in Stock Unit')->readOnly(),
                    Field::make('net_amount', FieldType::Currency, 'Net Amount')->readOnly(),
                    Field::make('is_free_item', FieldType::Check, 'Free')->readOnly()->inListView(),
                    Field::link('pricing_rule_id', 'pricing_rule', 'Pricing Rule')->readOnly(),
                    Field::make('rule_discount', FieldType::Float, 'Rule Discount (%)')->readOnly()->hidden(),
                    Field::link('account_id', 'account', 'Account')->readOnly(),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->readOnly(),
                    Field::make('invoice_detail_id', FieldType::Int, 'Invoice Line')->hidden(),
                    ...($kind === 'sales' ? [
                        Field::link('expense_account_id', 'account', 'Cost of Goods Account')->readOnly(),
                        Field::make('distributed_discount_amount', FieldType::Currency, 'Share of the Invoice Discount')->readOnly(),
                    ] : []),
                ]));

            $registry->register("{$kind}_return", fn () => DocTypeDefinition::make("{$kind}_return", "{$kind}_returns")
                ->module($module)->label(ucfirst($kind).' Return')->naming(NamingRule::Series)
                ->dateField('posting_date')->totalField('grand_total')->companyScoped()->submittable()
                ->controller($controller)
                ->fields([
                    Field::link($party, $partyType, $partyLabel)->required()->inListView()->inFilter(),
                    Field::link('return_against_id', $invoice, 'Return Against')->inListView()->inFilter()
                        ->description('Use "Make Return" on the invoice; it fills in what can be returned.'),
                    ...($kind === 'sales' ? [Field::make('without_receipt', FieldType::Check, 'Without Receipt')->inFilter()
                        ->description('The customer has no receipt: priced at today\'s price, and always approved by a manager\'s PIN.')] : []),
                    Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                    Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                    ...($kind === 'sales' ? [Field::link('territory_id', 'territory', 'Territory')->inFilter()->description('Empty: the invoice\'s territory, or the customer\'s.')] : []),
                    Field::column('column_break_1'),
                    Field::select('refund_mode', ['Credit on account', 'Refund'], 'Settle As')->required()->default('Credit on account')->inListView()->inFilter()
                        ->description($kind === 'sales'
                            ? 'Credit on account: lowers what the customer owes (the invoice first). Refund: money paid back now.'
                            : 'Credit on account: lowers what you owe the supplier (the invoice first). Refund: the supplier pays the money back now.'),
                    Field::link('payment_method_id', 'payment_method', 'Refund By')->linkFilters(['company_id' => '$company_id'])
                        ->description($kind === 'sales' ? 'Empty, for a refund: the territory\'s cash payment method.' : 'How the supplier pays the money back.'),
                    ...($kind === 'sales' ? [Field::make('cash_first', FieldType::Check, 'Cash First')->default('0')
                        ->description('For a refund of an invoice that isn\'t fully paid. On: money is given back first, up to what was paid on it, and the rest lowers the debt. Off: the debt goes down first.')] : []),
                    Field::make('update_stock', FieldType::Check, 'Update Stock')->default('1')
                        ->description($kind === 'sales' ? 'On: the goods come back into stock.' : 'On: the goods leave stock, back to the supplier.'),
                    ...($kind === 'sales' ? [Field::select('goods_condition', [SalesReturnController::GOOD, SalesReturnController::DAMAGED, SalesReturnController::MIXED], 'Goods Came Back')->required()->default(SalesReturnController::GOOD)
                        ->description('Damaged goods are kept apart in the Damaged Goods warehouse, and are not sold.')] : []),
                    Field::link('set_warehouse_id', 'warehouse', 'Warehouse')->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                    ...($kind === 'sales' ? [Field::select('return_reason', ['Damaged', 'Expired', 'Wrong item', 'Changed their mind'], 'Why It Came Back')->inFilter()] : []),
                    Field::section('items_section', 'Items'),
                    Field::table('items', "{$kind}_return_item", 'Items')->required(),
                    Field::section('taxes_section', 'Taxes'),
                    Field::table('taxes', 'invoice_tax', 'Taxes'),
                    Field::section('totals_section', 'Totals'),
                    Field::make('net_total', FieldType::Currency, 'Net Total')->readOnly(),
                    Field::make('total_taxes', FieldType::Currency, 'Total Taxes')->readOnly(),
                    Field::make('grand_total', FieldType::Currency, 'Grand Total')->readOnly()->inListView(),
                    Field::column('column_break_2'),
                    Field::data('status')->length(30)->readOnly()->inListView(),
                    Field::make('applied_to_invoice', FieldType::Currency, 'Applied to the Invoice')->readOnly(),
                    ...($kind === 'sales' ? [Field::make('refunded_amount', FieldType::Currency, 'Given Back')->readOnly()] : []),
                    Field::make('credit_used', FieldType::Currency, 'Credit Used on Other Invoices')->readOnly(),
                    Field::make('base_grand_total', FieldType::Currency, 'Grand Total (Company Currency)')->readOnly(),
                    Field::link('currency_id', 'currency', 'Currency')->readOnly(),
                    Field::make('conversion_rate', FieldType::Float, 'Exchange Rate')->readOnly(),
                    Field::link('price_list_id', 'price_list', 'Price List')->hidden(),
                    Field::link('tax_template_id', 'tax_template', 'Taxes Template')->hidden(),
                    ...($kind === 'sales' ? [
                        Field::link('receivable_account_id', 'account', 'Receivable Account')->readOnly(),
                        Field::link('discount_account_id', 'account', 'Discount Account')->readOnly()->hidden(),
                    ] : []),
                    Field::link('cost_center_id', 'cost_center', 'Cost Center')->hidden(),
                    ...($kind === 'sales' ? [
                        Field::section('approval_section', 'Manager Approval'),
                        Field::make('approval_pin', FieldType::Password, 'Manager PIN')
                            ->description('When a discount is above your limit, the customer goes over their credit limit, or money is refunded, a manager types their approval PIN here.'),
                        Field::data('approved_by', 'Approved By')->readOnly(),
                        Field::make('approved_by_id', FieldType::Int, 'Approved By (User)')->readOnly()->hidden(),
                        Field::data('approved_for', 'Approved For')->length(64)->readOnly()->hidden(),
                    ] : []),
                    Field::make('remarks', FieldType::Text, 'Remarks'),
                ]));
        }
    }

    /**
     * The sales invoice laid out as on NLD's field app: the customer, dates,
     * warehouse and price list in four columns, then stock and payment, the
     * items, and the totals with the discount beside the remarks. Every
     * section with fields has them side by side; tables keep the full width. What is
     * set up once or used now and then waits on the "More" tab. The purchase
     * invoice keeps the order its fields are declared in.
     *
     * @param  list<Field>  $fields
     * @return list<Field>
     */
    private static function invoiceLayout(string $kind, array $fields): array
    {
        if ($kind !== 'sales') {
            return $fields;
        }
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field->fieldname] = $field;
        }
        $layout = [
            // As on NLD's field app: the invoice's details in four columns, then (with no heading of its own) the
            // stock switch and the payment; the items with their totals box (discount included); then the remarks.
            Field::section('details_section', 'Invoice Details'),
            'company_id', 'posting_date', 'column_break_1', 'customer_id', 'due_date', Field::column('column_break_3'),
            'territory_id', 'set_warehouse_id', Field::column('column_break_4'), 'sales_person_id', 'price_list_id',
            Field::section('stock_payment_section', ''), 'update_stock', Field::column('column_break_5'), 'paid_now_method_id', Field::column('column_break_6'), 'paid_now_account_id', Field::column('column_break_22'), 'paid_now_amount', 'deposit_amount',
            'items_section', 'items',
            'totals_section', 'total', 'additional_discount_percentage', 'discount_amount', 'discount_account_id', 'receivable_account_id',
            'column_break_2', 'net_total', 'total_taxes', 'grand_total', Field::column('column_break_9'), 'outstanding_amount',
            Field::section('remarks_section', 'Remarks'), 'remarks',
            'approval_section', 'approval_pin', Field::column('column_break_10'), 'approved_by', 'approved_by_id', 'approved_for',
            Field::tab('more_tab', 'More'),
            'currency_id', 'conversion_rate', 'tax_template_id', Field::column('column_break_7'), 'payment_terms_template_id', 'cost_center_id', 'free_goods_account_id', 'delivery_van_id',
            Field::column('column_break_8'), 'status', 'base_grand_total', 'total_qty', 'print_item_images',
            'taxes_section', 'taxes', 'pos_review_section', 'pos_review', Field::column('column_break_11'), 'pos_reviewed_by',
            'commission_section', 'commission_rate', Field::column('column_break_12'), 'total_commission',
            'loyalty_section', 'loyalty_balance', Field::column('column_break_13'), 'redeem_points', Field::column('column_break_14'), 'loyalty_amount',
            Field::column('column_break_15'), 'loyalty_points',
            'referral_section', 'referral_code', 'referral_code_id', Field::column('column_break_16'), 'referral_discount',
            'instalment_section', 'instalment_count', Field::column('column_break_17'), 'down_payment', Field::column('column_break_18'), 'instalment_start',
            Field::column('column_break_19'), 'pay_rest', 'remind_customer',
            'schedule_section', 'planned_payments', 'payment_schedule', 'advances',
        ];

        $arranged = array_map(fn (string|Field $entry) => is_string($entry) ? $byName[$entry] : $entry, $layout);
        $placed = array_map(fn (Field $field) => $field->fieldname, $arranged);
        // A field added later and not placed above still shows, at the end of "More".
        $rest = array_filter($fields, fn (Field $field) => ! $field->type->isLayout() && ! in_array($field->fieldname, $placed, true));

        return [...$arranged, ...array_values($rest)];
    }
}
