<?php

namespace App\Accounting;

use App\Accounting\Controllers\AccountController;
use App\Accounting\Controllers\AssetCategoryController;
use App\Accounting\Controllers\AssetController;
use App\Accounting\Controllers\BankStatementController;
use App\Accounting\Controllers\BudgetController;
use App\Accounting\Controllers\CostCenterController;
use App\Accounting\Controllers\CurrencyExchangeController;
use App\Accounting\Controllers\FiscalYearController;
use App\Accounting\Controllers\JournalEntryController;
use App\Accounting\Controllers\PartnerController;
use App\Accounting\Controllers\PaymentMethodController;
use App\Accounting\Controllers\PettyCashBoxController;
use App\Accounting\Controllers\PettyCashVoucherController;
use App\Accounting\Controllers\YearClosingController;
use App\Accounting\Taxes\ItemTaxTemplateController;
use App\Accounting\Taxes\TaxTemplateController;
use App\Accounting\Taxes\WithholdingCategoryController;
use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;
use App\Metadata\NamingRule;

/** Doc types of the Accounting module (spec §6.1). */
final class AccountingDocTypes
{
    public static function register(DocTypeRegistry $registry): void
    {
        $registry->register('fiscal_year', fn () => DocTypeDefinition::make('fiscal_year', 'fiscal_years')
            ->module('accounting')->label('Fiscal Year')->titleField('year_name')->companyScoped()
            ->controller(FiscalYearController::class)
            ->fields([
                Field::data('year_name', 'Year Name')->required()->inListView()->inSearch()->description('For example 2026, or 2026-2027.'),
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::make('year_start_date', FieldType::Date, 'Start Date')->required()->inListView()->indexed(),
                Field::make('year_end_date', FieldType::Date, 'End Date')->required()->inListView()->indexed(),
                Field::make('is_closed', FieldType::Check, 'Closed')->readOnly()->inListView()
                    ->description('Set when the year is closed. Documents dated in a closed year can\'t be cancelled.'),
            ]));

        $registry->register('account', fn () => DocTypeDefinition::make('account', 'accounts')
            ->module('accounting')->label('Account')->titleField('account_name')->subtitleField('account_number')
            ->enabledField('is_enabled')->companyScoped()->controller(AccountController::class)
            ->fields([
                Field::data('account_name')->required()->translatable()->inListView()->inSearch(),
                Field::data('account_number')->length(30)->inListView()->inSearch(),
                Field::link('parent_account_id', 'account', 'Parent Account')->inListView()
                    ->linkFilters(['is_group' => true, 'company_id' => '$company_id'])
                    ->description('A group account this account belongs to.'),
                Field::make('is_group', FieldType::Check, 'Is Group')->inListView()->inFilter()
                    ->description('Groups hold other accounts; entries go to non-group accounts.'),
                Field::column('column_break_1'),
                Field::select('root_type', AccountTypes::ROOT_TYPES, 'Root Type')->required()->inFilter(),
                Field::select('account_type', AccountTypes::ACCOUNT_TYPES, 'Account Type')->inFilter(),
                Field::link('account_currency_id', 'currency', 'Account Currency')
                    ->description('Leave empty to use the company\'s currency.'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('cost_center', fn () => DocTypeDefinition::make('cost_center', 'cost_centers')
            ->module('accounting')->label('Cost Center')->titleField('cost_center_name')->enabledField('is_enabled')
            ->companyScoped()->controller(CostCenterController::class)
            ->fields([
                Field::data('cost_center_name')->required()->inListView()->inSearch(),
                Field::link('parent_cost_center_id', 'cost_center', 'Parent Cost Center')->inListView()
                    ->linkFilters(['is_group' => true, 'company_id' => '$company_id']),
                Field::make('is_group', FieldType::Check, 'Is Group')->inListView(),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('currency_exchange', fn () => DocTypeDefinition::make('currency_exchange', 'currency_exchanges')
            ->module('accounting')->label('Currency Exchange')->dateField('rate_date')->companyScoped()
            ->controller(CurrencyExchangeController::class)
            ->fields([
                Field::make('rate_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::link('from_currency_id', 'currency', 'From Currency')->required()->inListView()->inFilter(),
                Field::link('to_currency_id', 'currency', 'To Currency')->required()->inListView()->inFilter(),
                Field::make('exchange_rate', FieldType::Float, 'Rate')->required()->inListView()
                    ->description('How much 1 of the "from" currency is in the "to" currency, e.g. 1 USD = 1470 IQD. Your own market rate.'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
            ]));

        $registry->register('asset_category', fn () => DocTypeDefinition::make('asset_category', 'asset_categories')
            ->module('accounting')->label('Asset Category')->titleField('category_name')
            ->companyScoped()->controller(AssetCategoryController::class)
            ->fields([
                Field::data('category_name', 'Category')->required()->inListView()->inSearch()->description('For example Vehicles, Machinery, Furniture, Buildings.'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::link('fixed_asset_account_id', 'account', 'Fixed Asset Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'root_type' => 'Asset', 'company_id' => '$company_id'])
                    ->description('Where the assets\' cost sits; use it on the purchase invoice line.'),
                Field::link('accumulated_depreciation_account_id', 'account', 'Accumulated Depreciation Account')->required()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::link('depreciation_expense_account_id', 'account', 'Depreciation Expense Account')->required()
                    ->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id']),
                Field::column('column_break_1'),
                Field::select('depreciation_method', ['Straight Line', 'Written Down Value'], 'Method')->required()->default('Straight Line')
                    ->description('Straight Line: the same amount each period. Written Down Value: a fixed % of what is left each year.'),
                Field::make('useful_life_months', FieldType::Int, 'Useful Life (Months)')->description('For example 60 for five years.'),
                Field::select('frequency_months', ['1', '3', '6', '12'], 'Depreciate Every (Months)')->required()->default('1'),
                Field::make('depreciation_rate', FieldType::Float, 'Rate per Year (%)')->description('Written Down Value only.'),
            ]));

        $registry->register('asset_depreciation_schedule', fn () => DocTypeDefinition::make('asset_depreciation_schedule', 'asset_depreciation_schedules')
            ->module('accounting')->label('Depreciation Schedule')->child()
            ->fields([
                Field::make('schedule_date', FieldType::Date, 'Date')->readOnly()->inListView(),
                Field::make('amount', FieldType::Currency, 'Depreciation')->readOnly()->inListView(),
                Field::make('accumulated', FieldType::Currency, 'Accumulated')->readOnly()->inListView(),
                Field::data('journal_entry', 'Journal Entry')->readOnly()->inListView(),
                Field::make('journal_entry_id', FieldType::Int, 'Journal Entry ID')->readOnly()->hidden(),
            ]));

        $registry->register('asset', fn () => DocTypeDefinition::make('asset', 'assets')
            ->module('accounting')->label('Asset')->naming(NamingRule::Series)->titleField('asset_name')
            ->dateField('purchase_date')->totalField('gross_amount')->companyScoped()->submittable()
            ->controller(AssetController::class)
            ->fields([
                Field::data('asset_name', 'Asset Name')->required()->inListView()->inSearch(),
                Field::link('asset_category_id', 'asset_category', 'Category')->required()->inListView()->inFilter()->linkFilters(['company_id' => '$company_id']),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::data('serial_no', 'Serial / Plate No.')->inSearch(),
                Field::data('purchase_invoice', 'Purchase Invoice')->inSearch()->description('The supplier invoice it was bought on (its line uses the category\'s fixed asset account).'),
                Field::column('column_break_1'),
                Field::link('branch_id', 'branch', 'Branch')->inFilter(),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Depreciation is charged here.'),
                Field::data('location', 'Location'),
                Field::data('custodian', 'Custodian'),
                Field::data('status')->length(30)->readOnly()->inListView()->inFilter(),
                Field::section('value_section', 'Value and Depreciation'),
                Field::make('purchase_date', FieldType::Date, 'Purchase Date')->required()->default('Today')->inListView(),
                Field::make('available_for_use_date', FieldType::Date, 'Depreciation Starts')->required()->default('Today')
                    ->description('Usually the day it was put to use. For an asset already depreciated: the day that depreciation runs to. The first period ends one period later.'),
                Field::make('gross_amount', FieldType::Currency, 'Cost')->required()->inListView(),
                Field::make('salvage_value', FieldType::Currency, 'Salvage Value')->description('What it will still be worth at the end. It is never depreciated.'),
                Field::make('opening_accumulated_depreciation', FieldType::Currency, 'Already Depreciated')
                    ->description('For an asset you owned before Zanix: depreciation already booked. Then give its remaining life, from "Depreciation Starts".'),
                Field::column('column_break_2'),
                Field::select('depreciation_method', ['Straight Line', 'Written Down Value'], 'Method')->description('Empty: the category\'s.'),
                Field::make('useful_life_months', FieldType::Int, 'Useful Life (Months)')->description('Empty: the category\'s.'),
                Field::select('frequency_months', ['1', '3', '6', '12'], 'Depreciate Every (Months)')->description('Empty: the category\'s.'),
                Field::make('depreciation_rate', FieldType::Float, 'Rate per Year (%)')->description('Written Down Value only. Empty: the category\'s.'),
                Field::make('accumulated_depreciation', FieldType::Currency, 'Accumulated Depreciation')->readOnly(),
                Field::make('value_after_depreciation', FieldType::Currency, 'Book Value')->readOnly()->inListView(),
                Field::make('disposal_date', FieldType::Date, 'Scrapped On')->readOnly(),
                Field::section('schedule_section', 'Depreciation Schedule'),
                Field::table('schedule', 'asset_depreciation_schedule', 'Schedule')->readOnly()
                    ->description('Made when the asset is submitted. Each line is posted on its date as a depreciation journal entry.'),
            ]));

        $registry->register('petty_cash_box', fn () => DocTypeDefinition::make('petty_cash_box', 'petty_cash_boxes')
            ->module('accounting')->label('Petty Cash Box')->titleField('box_name')->enabledField('is_enabled')
            ->companyScoped()->controller(PettyCashBoxController::class)
            ->fields([
                Field::data('box_name', 'Box Name')->required()->inListView()->inSearch()->description('For example "Erbil shop" or "Hawre (driver)".'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::link('account_id', 'account', 'Cash Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('A cash account for this box alone, e.g. "Petty Cash - Erbil shop". Add it in the chart of accounts first.'),
                Field::data('custodian', 'Custodian')->inListView()->description('Who keeps the box. To let them see only this box, restrict them to it under Users → Restrictions.'),
                Field::column('column_break_1'),
                Field::link('branch_id', 'branch', 'Branch')->inFilter(),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Spending is charged here unless a line chooses another.'),
                Field::make('float_amount', FieldType::Currency, 'Float')->description('What the box holds when full. Top up brings it back to this.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('petty_cash_expense', fn () => DocTypeDefinition::make('petty_cash_expense', 'petty_cash_expenses')
            ->module('accounting')->label('Petty Cash Expense')->child()
            ->fields([
                Field::link('account_id', 'account', 'Expense Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id']),
                Field::data('description', 'Description')->length(255)->inListView(),
                Field::make('amount', FieldType::Currency, 'Amount')->required()->inListView(),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->inListView()->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
            ]));

        $registry->register('petty_cash_voucher', fn () => DocTypeDefinition::make('petty_cash_voucher', 'petty_cash_vouchers')
            ->module('accounting')->label('Petty Cash Voucher')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('total')->companyScoped()->submittable()
            ->controller(PettyCashVoucherController::class)
            ->fields([
                Field::link('petty_cash_box_id', 'petty_cash_box', 'Petty Cash Box')->required()->inListView()->inFilter()->linkFilters(['is_enabled' => true]),
                Field::make('posting_date', FieldType::Date, 'Date')->required()->default('Today')->inListView()->inFilter(),
                Field::data('paid_to', 'Paid To')->inListView()->inSearch(),
                Field::column('column_break_1'),
                Field::link('company_id', 'company', 'Company')->readOnly()->inFilter()->description('The box\'s company.'),
                Field::make('total', FieldType::Currency, 'Total')->readOnly()->inListView(),
                Field::section('expenses_section', 'Expenses'),
                Field::table('expenses', 'petty_cash_expense', 'Expenses')->required()->description('Attach the receipts to the voucher.'),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));

        $registry->register('bank_statement_line', fn () => DocTypeDefinition::make('bank_statement_line', 'bank_statement_lines')
            ->module('accounting')->label('Bank Statement Line')->child()
            ->fields([
                Field::make('posting_date', FieldType::Date, 'Date')->required()->inListView(),
                Field::data('description', 'Description')->length(255)->inListView(),
                Field::data('reference', 'Reference')->inListView(),
                Field::make('deposit', FieldType::Currency, 'Deposit')->inListView()->description('Money into the account.'),
                Field::make('withdrawal', FieldType::Currency, 'Withdrawal')->inListView()->description('Money out of the account.'),
                Field::data('matched_voucher', 'Matched Entry')->inListView()
                    ->description('The payment, cheque or journal entry in Zanix that moved this money (Match automatically fills it).'),
                Field::data('matched_type', 'Entry Type')->length(64)->readOnly()->hidden(),
                Field::make('gl_entry_id', FieldType::Int, 'Ledger Entry')->readOnly()->hidden(),
            ]));

        $registry->register('bank_statement', fn () => DocTypeDefinition::make('bank_statement', 'bank_statements')
            ->module('accounting')->label('Bank Statement')->naming(NamingRule::Series)
            ->dateField('to_date')->companyScoped()->submittable()
            ->controller(BankStatementController::class)
            ->fields([
                Field::link('account_id', 'account', 'Bank Account')->required()->inListView()->inFilter()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::make('from_date', FieldType::Date, 'From')->required(),
                Field::make('to_date', FieldType::Date, 'To')->required()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::make('opening_balance', FieldType::Currency, 'Opening Balance')->description('As printed on the statement.'),
                Field::make('closing_balance', FieldType::Currency, 'Closing Balance')->description('As printed on the statement.'),
                Field::data('status')->length(20)->readOnly()->inListView()->inFilter(),
                Field::section('lines_section', 'Statement Lines'),
                Field::table('lines', 'bank_statement_line', 'Lines')
                    ->description('Type the lines or use Import CSV, then Match automatically. Every line must match an entry before you submit.'),
                Field::section('totals_section', 'Totals'),
                Field::make('total_deposits', FieldType::Currency, 'Deposits')->readOnly(),
                Field::make('total_withdrawals', FieldType::Currency, 'Withdrawals')->readOnly(),
                Field::column('column_break_2'),
                Field::make('difference', FieldType::Currency, 'Difference')->readOnly()
                    ->description('Opening + deposits − withdrawals − closing. 0 when the lines are complete.'),
                Field::make('unmatched', FieldType::Int, 'Lines Not Matched')->readOnly()->inListView(),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));

        $registry->register('payment_method', fn () => DocTypeDefinition::make('payment_method', 'payment_methods')
            ->module('accounting')->label('Payment Method')->titleField('method_name')->enabledField('is_enabled')
            ->companyScoped()->controller(PaymentMethodController::class)
            ->fields([
                Field::data('method_name', 'Payment Method')->required()->inListView()->inSearch()
                    ->description('For example Cash, FIB, ZainCash, FastPay, Qi Card, bank card, bank transfer.'),
                Field::link('account_id', 'account', 'Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Money received with this method goes to this account.'),
                Field::link('fee_account_id', 'account', 'Fee Account')->linkFilters(['is_group' => false, 'root_type' => 'Expense', 'company_id' => '$company_id'])
                    ->description('For exchange offices and banks that charge per transfer: the fee typed on a payment goes to this expense account.'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('journal_entry_account', fn () => DocTypeDefinition::make('journal_entry_account', 'journal_entry_accounts')
            ->module('accounting')->label('Journal Entry Account')->child()
            ->fields([
                Field::link('account_id', 'account', 'Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('debit_in_account_currency', FieldType::Currency, 'Debit')->inListView(),
                Field::make('credit_in_account_currency', FieldType::Currency, 'Credit')->inListView(),
                Field::make('exchange_rate', FieldType::Float, 'Exchange Rate')
                    ->description('Only for accounts in another currency; filled from the day\'s rate.'),
                Field::make('debit', FieldType::Currency, 'Debit (company currency)')->readOnly(),
                Field::make('credit', FieldType::Currency, 'Credit (company currency)')->readOnly(),
                Field::data('user_remark', 'Remark')->length(255),
            ]));

        $registry->register('journal_entry', fn () => DocTypeDefinition::make('journal_entry', 'journal_entries')
            ->module('accounting')->label('Journal Entry')->naming(NamingRule::Series)->titleField('title')
            ->dateField('posting_date')->totalField('total_debit')->companyScoped()->submittable()
            ->controller(JournalEntryController::class)
            ->fields([
                Field::make('posting_date', FieldType::Date, 'Posting Date')->required()->default('Today')->inListView()->inFilter(),
                Field::select('entry_type', AccountTypes::ENTRY_TYPES, 'Entry Type')->required()->default('Journal Entry')->inListView()->inFilter(),
                Field::data('title')->inListView()->inSearch(),
                Field::column('column_break_1'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::section('accounts_section', 'Accounts'),
                Field::table('accounts', 'journal_entry_account', 'Accounts')->required(),
                Field::make('total_debit', FieldType::Currency, 'Total Debit')->readOnly()->inListView(),
                Field::make('total_credit', FieldType::Currency, 'Total Credit')->readOnly(),
                Field::make('user_remark', FieldType::Text, 'Remark'),
            ]));

        $registry->register('partner', fn () => DocTypeDefinition::make('partner', 'partners')
            ->module('accounting')->label('Partner')->titleField('partner_name')->enabledField('is_enabled')
            ->companyScoped()->controller(PartnerController::class)
            ->fields([
                Field::data('partner_name', 'Partner Name')->required()->inListView()->inSearch(),
                Field::make('share_percent', FieldType::Float, 'Share (%)')->required()->inListView()
                    ->description('This partner\'s share of the yearly profit or loss. The shares of a company\'s partners must add up to 100%.'),
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::link('capital_account_id', 'account', 'Capital Account')->inListView()
                    ->linkFilters(['is_group' => false, 'root_type' => 'Equity', 'company_id' => '$company_id'])
                    ->description('Leave empty to create one in the chart. The year-end profit split is posted here.'),
                Field::link('withdrawal_account_id', 'account', 'Withdrawal Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Equity', 'company_id' => '$company_id'])
                    ->description('Leave empty to create one in the chart. Money the partner takes out during the year is posted here.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));

        $registry->register('year_closing', fn () => DocTypeDefinition::make('year_closing', 'year_closings')
            ->module('accounting')->label('Year Closing')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('net_profit')->companyScoped()->submittable()
            ->controller(YearClosingController::class)
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::link('fiscal_year_id', 'fiscal_year', 'Fiscal Year')->required()->inListView()->inFilter()
                    ->linkFilters(['company_id' => '$company_id']),
                Field::make('posting_date', FieldType::Date, 'Posting Date')->readOnly()->inListView()
                    ->description('The last day of the fiscal year.'),
                Field::column('column_break_1'),
                Field::make('split_among_partners', FieldType::Check, 'Split Among Partners')
                    ->description('Post each partner\'s share of the profit or loss to their capital account, using the shares on the partner records.'),
                Field::link('closing_account_id', 'account', 'Closing Account')
                    ->linkFilters(['is_group' => false, 'root_type' => 'Equity', 'company_id' => '$company_id'])
                    ->description('Where the profit or loss goes when it is not split among partners. Leave empty to use the company\'s retained earnings account.'),
                Field::make('net_profit', FieldType::Currency, 'Net Profit (Loss)')->readOnly()->inListView()
                    ->description('Income minus expenses for the year; a loss is negative. Worked out again when submitted.'),
                Field::make('remarks', FieldType::Text, 'Remarks'),
            ]));

        $registry->register('budget_account', fn () => DocTypeDefinition::make('budget_account', 'budget_accounts')
            ->module('accounting')->label('Budget Account')->child()
            ->fields([
                Field::link('account_id', 'account', 'Account')->required()->inListView()
                    ->linkFilters(['root_type' => 'Expense', 'company_id' => '$company_id'])
                    ->description('An expense account, or a group to cover every account inside it.'),
                Field::make('budget_amount', FieldType::Currency, 'Budget Amount')->required()->inListView(),
            ]));

        $registry->register('budget', fn () => DocTypeDefinition::make('budget', 'budgets')
            ->module('accounting')->label('Budget')->naming(NamingRule::Series)
            ->totalField('total_budget')->companyScoped()->submittable()
            ->controller(BudgetController::class)
            ->fields([
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::link('fiscal_year_id', 'fiscal_year', 'Fiscal Year')->required()->inListView()->inFilter()
                    ->linkFilters(['company_id' => '$company_id']),
                Field::column('column_break_1'),
                Field::link('cost_center_id', 'cost_center', 'Cost Center')->required()->inListView()->inFilter()
                    ->linkFilters(['company_id' => '$company_id'])
                    ->description('The branch or department this budget limits.'),
                Field::select('action_if_exceeded', ['Stop', 'Warn'], 'If Exceeded')->required()->default('Stop')->inListView()->inFilter()
                    ->description('Stop: an entry that goes over the budget is refused. Warn: it is saved and the user is told.'),
                Field::section('accounts_section', 'Accounts'),
                Field::table('accounts', 'budget_account', 'Accounts')->required(),
                Field::make('total_budget', FieldType::Currency, 'Total Budget')->readOnly()->inListView(),
            ]));

        $registry->register('tax_template_row', fn () => DocTypeDefinition::make('tax_template_row', 'tax_template_rows')
            ->module('accounting')->label('Tax')->child()
            ->fields([
                Field::link('account_id', 'account', 'Tax Account')->required()->inListView()->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('rate', FieldType::Float, 'Rate (%)')->required()->inListView()
                    ->description('The rate for items without their own (see Item Tax Template).'),
                Field::data('description')->inListView()->description('Printed on invoices, e.g. Sales tax 10%.'),
                Field::make('included_in_price', FieldType::Check, 'Included in Price')->inListView()
                    ->description('On: prices already include this tax. Off: it is added on top.'),
            ]));

        $registry->register('tax_template', fn () => DocTypeDefinition::make('tax_template', 'tax_templates')
            ->module('accounting')->label('Tax Template')->titleField('template_name')->enabledField('is_enabled')->companyScoped()
            ->controller(TaxTemplateController::class)
            ->fields([
                Field::data('template_name', 'Template Name')->required()->inListView()->inSearch()->description('For example Sales tax, or No tax.'),
                Field::select('tax_type', ['Sales', 'Purchase'], 'For')->required()->default('Sales')->inListView()->inFilter(),
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::make('is_default', FieldType::Check, 'Default')->inListView()->description('Used on new documents of this kind.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                Field::table('taxes', 'tax_template_row', 'Taxes')->required(),
            ]));

        $registry->register('item_tax_template_row', fn () => DocTypeDefinition::make('item_tax_template_row', 'item_tax_template_rows')
            ->module('accounting')->label('Item Tax Rate')->child()
            ->fields([
                Field::link('account_id', 'account', 'Tax Account')->required()->inListView()->linkFilters(['is_group' => false, 'company_id' => '$company_id']),
                Field::make('rate', FieldType::Float, 'Rate (%)')->required()->inListView()->description('0 for items exempt from this tax.'),
            ]));

        $registry->register('item_tax_template', fn () => DocTypeDefinition::make('item_tax_template', 'item_tax_templates')
            ->module('accounting')->label('Item Tax Template')->titleField('template_name')->companyScoped()
            ->controller(ItemTaxTemplateController::class)
            ->fields([
                Field::data('template_name', 'Template Name')->required()->inListView()->inSearch()
                    ->description('For example Recharge cards 20%, or Tax exempt. Set it on items or item groups.'),
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::table('rates', 'item_tax_template_row', 'Rates')->required(),
            ]));

        $registry->register('item_tax', fn () => DocTypeDefinition::make('item_tax', 'item_taxes')
            ->module('accounting')->label('Item Tax')->child()
            ->fields([
                Field::link('item_tax_template_id', 'item_tax_template', 'Item Tax Template')->required()->inListView(),
            ]));

        $registry->register('tax_withholding_category', fn () => DocTypeDefinition::make('tax_withholding_category', 'tax_withholding_categories')
            ->module('accounting')->label('Tax Withholding Category')->titleField('category_name')->companyScoped()
            ->controller(WithholdingCategoryController::class)
            ->fields([
                Field::data('category_name', 'Category Name')->required()->inListView()->inSearch()->description('For example Contractors 3.3%.'),
                Field::link('company_id', 'company', 'Company')->required()->inListView()->inFilter(),
                Field::make('rate', FieldType::Float, 'Rate (%)')->required()->inListView(),
                Field::link('account_id', 'account', 'Account')->required()->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Withholding tax payable (deducted from suppliers) or receivable (withheld by customers).'),
            ]));
    }
}
