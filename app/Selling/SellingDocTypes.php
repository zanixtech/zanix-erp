<?php

namespace App\Selling;

use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;
use App\Metadata\NamingRule;
use App\Selling\Controllers\CustomerController;
use App\Selling\Controllers\ItemPriceController;
use App\Selling\Controllers\PartyGroupController;
use App\Selling\Controllers\PriceListController;
use App\Selling\Controllers\SupplierController;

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

        $registry->register('customer', fn () => DocTypeDefinition::make('customer', 'customers')
            ->module('selling')->label('Customer')->naming(NamingRule::ManualOrSeries)->titleField('customer_name')->subtitleField('phone')->enabledField('is_enabled')
            ->controller(CustomerController::class)
            ->fields([
                Field::data('customer_name', 'Customer Name')->required()->translatable()->inListView()->inSearch(),
                Field::link('customer_group_id', 'customer_group', 'Customer Group')->required()->inListView()->inFilter(),
                Field::select('party_type', ['Company', 'Individual'], 'Type')->required()->default('Company')->inFilter(),
                Field::data('tax_id', 'Tax ID')->length(40)->inSearch()->description('The unified tax number issued by the tax office. Printed on invoices.'),
                Field::column('column_break_1'),
                Field::make('phone', FieldType::Phone, 'Phone')->length(40)->inListView()->inSearch(),
                Field::make('email', FieldType::Email, 'Email'),
                Field::make('address', FieldType::Text, 'Address'),
                Field::link('default_price_list_id', 'price_list', 'Price List')->linkFilters(['selling' => true]),
                Field::link('tax_withholding_category_id', 'tax_withholding_category', 'Tax Withholding')
                    ->description('When this customer withholds tax from what they pay you (e.g. 3.3%).'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                Field::section('credit_section', 'Credit Limits'),
                Field::table('credit_limits', 'customer_credit_limit', 'Credit Limits')
                    ->description('Per company. Sales over the limit are blocked unless a manager approves them. No row: unlimited.'),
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
                Field::link('default_currency_id', 'currency', 'Currency')->description('The currency this supplier bills in, e.g. USD.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
            ]));
    }
}
