<?php

namespace App\Accounting;

use App\Accounting\Controllers\AccountController;
use App\Accounting\Controllers\CostCenterController;
use App\Accounting\Controllers\CurrencyExchangeController;
use App\Accounting\Controllers\FiscalYearController;
use App\Accounting\Controllers\JournalEntryController;
use App\Accounting\Controllers\PaymentMethodController;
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
                Field::data('account_name')->required()->inListView()->inSearch(),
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

        $registry->register('payment_method', fn () => DocTypeDefinition::make('payment_method', 'payment_methods')
            ->module('accounting')->label('Payment Method')->titleField('method_name')->enabledField('is_enabled')
            ->companyScoped()->controller(PaymentMethodController::class)
            ->fields([
                Field::data('method_name', 'Payment Method')->required()->inListView()->inSearch()
                    ->description('For example Cash, FIB, ZainCash, FastPay, Qi Card, bank card, bank transfer.'),
                Field::link('account_id', 'account', 'Account')->required()->inListView()
                    ->linkFilters(['is_group' => false, 'company_id' => '$company_id'])
                    ->description('Money received with this method goes to this account.'),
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
    }
}
