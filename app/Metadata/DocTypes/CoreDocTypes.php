<?php

namespace App\Metadata\DocTypes;

use App\Accounting\Controllers\CompanyController;
use App\Metadata\AutoRepeat\AutoRepeatController;
use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;

/** Doc types of the core platform. */
final class CoreDocTypes
{
    public static function register(DocTypeRegistry $registry): void
    {
        $registry->register('currency', fn () => DocTypeDefinition::make('currency', 'currencies')
            ->module('setup')
            ->label('Currency')
            ->titleField('code')
            ->subtitleField('currency_name')
            ->enabledField('is_enabled')
            ->fields([
                Field::data('code', 'Currency Code')->length(3)->required()->unique()->inListView()->inSearch()
                    ->description('Three-letter ISO code, for example IQD or USD.'),
                Field::data('currency_name')->required()->inListView()->inSearch(),
                Field::data('symbol')->length(10)->inListView(),
                Field::column('column_break_1'),
                Field::make('fraction_digits', FieldType::Int, 'Decimals Shown')->required()
                    ->description('Decimals shown on screen and in print, for example 0 for IQD and 2 for USD. Amounts are always stored to 3 decimals.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->inListView()->inFilter()
                    ->description('Only enabled currencies can be chosen on companies and documents.'),
            ]));

        $registry->register('branch', fn () => DocTypeDefinition::make('branch', 'branches')
            ->module('setup')
            ->label('Branch')
            ->titleField('branch_name')
            ->companyScoped()
            ->fields([
                Field::data('branch_name')->required()->unique()->inListView()->inSearch(),
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
            ]));

        $registry->register('company', fn () => DocTypeDefinition::make('company', 'companies')
            ->module('setup')
            ->label('Company')
            ->titleField('name')
            ->controller(CompanyController::class)
            ->fields([
                Field::data('name', 'Company Name')->required()->unique()->inListView()->inSearch(),
                Field::data('abbreviation')->length(10)->required()->unique()->inListView()
                    ->description('Short code used in document numbers, for example ZT.'),
                Field::column('column_break_1'),
                Field::link('default_currency_id', 'currency', 'Default Currency')->required()->inListView()->inFilter(),
                Field::data('tax_id', 'Tax ID')->inSearch()
                    ->description('The unified tax number issued by the tax office. Printed on invoices.'),
                Field::make('taxes_enabled', FieldType::Check, 'Taxes Enabled')
                    ->description('Off: no taxes are added to this company\'s documents.'),
                Field::section('contact_section', 'Address and Contact'),
                Field::make('address', FieldType::Text, 'Address')->description('Printed under your company name on invoices and other documents.'),
                Field::column('column_break_contact'),
                Field::make('phone', FieldType::Phone, 'Phone')->length(40)->description('Printed with the address.'),
                Field::make('email', FieldType::Email, 'Email')->length(190)->description('Printed with the address.'),
                Field::section('accounting_section', 'Accounting'),
                Field::link('retained_earnings_account_id', 'account', 'Retained Earnings Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Equity'])
                    ->description('Closing a fiscal year moves its profit or loss here, unless it is split among the partners.'),
                Field::section('stock_section', 'Stock'),
                Field::select('stock_valuation_method', ['FIFO', 'Moving Average'], 'Costing Method')->required()->default('FIFO')
                    ->description('How stock is valued: FIFO (first in, first out) or the moving average cost. An item can override it.'),
                Field::make('allow_negative_stock', FieldType::Check, 'Allow Negative Stock')
                    ->description('Off: an issue or sale larger than the stock on hand is refused.'),
                Field::link('default_inventory_account_id', 'account', 'Stock Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Asset'])
                    ->description('The value of stock in the warehouses is kept here.'),
                Field::link('stock_adjustment_account_id', 'account', 'Stock Adjustment Account')
                    ->linkFilters(['is_group' => false])
                    ->description('The other side of stock receipts, issues and count differences, unless a row chooses another.'),
                Field::link('stock_surplus_account_id', 'account', 'Stock Surplus Account')
                    ->linkFilters(['is_group' => false])
                    ->description('Optional: where stock counts post surpluses (more found than in the books). Empty: the stock adjustment account.'),
                Field::link('default_cogs_account_id', 'account', 'Cost of Goods Sold Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Expense'])
                    ->description('What sold stock cost is posted here.'),
                Field::link('opening_stock_account_id', 'account', 'Opening Stock Account')
                    ->linkFilters(['is_group' => false])
                    ->description('The other side of opening stock entered with a stock count, usually Opening Balance Equity.'),
                Field::section('selling_section', 'Selling and Buying'),
                Field::make('uses_delivery_notes', FieldType::Check, 'Uses Delivery Notes')
                    ->description('On: goods leave stock with a Delivery Note, and invoices don\'t move stock. Off (shops): the invoice takes them out.'),
                Field::make('uses_purchase_receipts', FieldType::Check, 'Uses Purchase Receipts')
                    ->description('On: goods enter stock with a Purchase Receipt, and purchase invoices don\'t move stock. Off: the purchase invoice adds them.'),
                Field::link('default_receivable_account_id', 'account', 'Receivable Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Asset'])
                    ->description('What customers owe is kept here.'),
                Field::link('default_payable_account_id', 'account', 'Payable Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Liability'])
                    ->description('What the company owes suppliers is kept here.'),
                Field::link('default_income_account_id', 'account', 'Sales Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Income'])
                    ->description('Sales are posted here unless an item or invoice line chooses another.'),
                Field::link('exchange_gain_account_id', 'account', 'Exchange Gain Account')->linkFilters(['is_group' => false])
                    ->description('Gains when a payment in another currency is worth more than its invoice.'),
                Field::link('exchange_loss_account_id', 'account', 'Exchange Loss Account')->linkFilters(['is_group' => false]),
                Field::link('stock_received_not_billed_account_id', 'account', 'Received Not Billed Account')->linkFilters(['is_group' => false, 'root_type' => 'Liability'])
                    ->description('Goods received before the supplier\'s invoice wait here until it arrives.'),
                Field::link('cheques_received_account_id', 'account', 'Cheques Received Account')->linkFilters(['is_group' => false, 'root_type' => 'Asset'])
                    ->description('Cheques from customers wait here until they clear into the bank.'),
                Field::link('cheques_issued_account_id', 'account', 'Cheques Issued Account')->linkFilters(['is_group' => false, 'root_type' => 'Liability'])
                    ->description('Cheques given to suppliers wait here until the bank pays them.'),
                Field::section('visits_section', 'Customer Visits'),
                Field::make('visit_distance', FieldType::Int, 'Check-in Distance (m)')->default('50')
                    ->description('How close to a customer\'s saved location a rep must be to check in. Phone GPS is often 20 to 40 m off indoors.'),
                Field::make('visit_required', FieldType::Check, 'Check In Before Selling')->default('0')
                    ->description('Reps who record visits must be checked in at the customer to submit a sales invoice, a payment from them or a delivery note.'),
            ]));

        $registry->register('auto_repeat', fn () => DocTypeDefinition::make('auto_repeat', 'auto_repeats')
            ->module('setup')->label('Recurring Document')->titleField('title')->enabledField('is_enabled')
            ->controller(AutoRepeatController::class)
            ->fields([
                Field::data('title')->readOnly()->inListView()->inSearch(),
                Field::data('reference_doctype', 'Document Type')->length(64)->required()->inFilter()
                    ->description('Filled in by the Repeat button on a document, for example journal_entry.'),
                Field::data('reference_name', 'Copy Of')->required()->inListView()->inSearch()
                    ->description('The document copied each time, for example JV-2026-00001.'),
                Field::select('frequency', ['Daily', 'Weekly', 'Monthly', 'Quarterly', 'Half-yearly', 'Yearly'], 'Repeat')->required()->default('Monthly')->inListView()->inFilter(),
                Field::make('submit_on_create', FieldType::Check, 'Submit Automatically')
                    ->description('Off: each copy is saved as a draft for someone to check and submit.'),
                Field::column('column_break_1'),
                Field::make('start_date', FieldType::Date, 'Start Date')->required()->description('The date of the first copy.'),
                Field::make('end_date', FieldType::Date, 'End Date')->description('Leave empty to repeat until it is switched off.'),
                Field::make('next_date', FieldType::Date, 'Next Copy On')->readOnly()->inListView(),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                Field::data('last_created', 'Last Copy')->readOnly(),
                Field::make('last_error', FieldType::Text, 'Last Problem')->readOnly(),
            ]));
    }
}
