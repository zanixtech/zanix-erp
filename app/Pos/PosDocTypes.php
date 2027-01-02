<?php

namespace App\Pos;

use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\FieldType;
use App\Metadata\NamingRule;
use App\Pos\Controllers\PosProfileController;
use App\Pos\Controllers\PosShiftController;

/** Point of sale (spec §6.4): profiles and cashier shifts. */
final class PosDocTypes
{
    public static function register(DocTypeRegistry $registry): void
    {
        $registry->register('pos_profile_method', fn () => DocTypeDefinition::make('pos_profile_method', 'pos_profile_methods')
            ->module('pos')->label('POS Payment Method')->child()
            ->fields([
                Field::link('payment_method_id', 'payment_method', 'Payment Method')->required()->inListView()->linkFilters(['company_id' => '$company_id', 'is_enabled' => true]),
            ]));

        $registry->register('pos_profile', fn () => DocTypeDefinition::make('pos_profile', 'pos_profiles')
            ->module('pos')->label('POS Profile')->titleField('profile_name')->enabledField('is_enabled')
            ->companyScoped()->controller(PosProfileController::class)
            ->fields([
                Field::data('profile_name', 'Profile')->required()->inListView()->inSearch()->description('A till or a shop, e.g. "Erbil shop till 1".'),
                Field::link('company_id', 'company', 'Company')->required()->inFilter(),
                Field::link('warehouse_id', 'warehouse', 'Sells From')->required()->inListView()->linkFilters(['company_id' => '$company_id', 'is_group' => false, 'is_damaged' => false]),
                Field::link('branch_id', 'branch', 'Branch')->inFilter(),
                Field::column('column_break_1'),
                Field::link('price_list_id', 'price_list', 'Price List')->linkFilters(['selling' => true])->description('Empty: the customer\'s, else the standard selling list.'),
                Field::link('customer_id', 'customer', 'Walk-in Customer')->description('Used when the cashier doesn\'t choose a customer.'),
                Field::link('cash_method_id', 'payment_method', 'Cash Method')->required()->linkFilters(['company_id' => '$company_id', 'is_enabled' => true])
                    ->description('The cash drawer. Offline sales are cash only.'),
                Field::make('is_enabled', FieldType::Check, 'Enabled')->default('1')->inFilter(),
                Field::section('methods_section', 'Other Payment Methods'),
                Field::table('methods', 'pos_profile_method', 'Methods')->description('FIB, ZainCash, card … accepted at this till besides cash.'),
            ]));

        $registry->register('pos_shift_count', fn () => DocTypeDefinition::make('pos_shift_count', 'pos_shift_counts')
            ->module('pos')->label('Shift Count')->child()
            ->fields([
                // Not read-only: it pairs each amount with its method. The rows themselves always follow the till's methods.
                Field::link('payment_method_id', 'payment_method', 'Payment Method')->inListView(),
                Field::make('opening_amount', FieldType::Currency, 'Opening')->inListView(),
                Field::make('expected_amount', FieldType::Currency, 'Expected')->readOnly()->inListView(),
                Field::make('counted_amount', FieldType::Currency, 'Counted')->inListView(),
                Field::make('difference', FieldType::Currency, 'Difference')->readOnly()->inListView(),
            ]));

        $registry->register('pos_shift', fn () => DocTypeDefinition::make('pos_shift', 'pos_shifts')
            ->module('pos')->label('POS Shift')->naming(NamingRule::Series)
            ->dateField('posting_date')->totalField('total_sales')->companyScoped()->submittable()
            ->controller(PosShiftController::class)
            ->fields([
                Field::link('pos_profile_id', 'pos_profile', 'POS Profile')->required()->inListView()->inFilter()->linkFilters(['is_enabled' => true]),
                Field::data('cashier', 'Cashier')->readOnly()->inListView()->inFilter(),
                Field::make('posting_date', FieldType::Date, 'Date')->readOnly()->inListView()->inFilter(),
                Field::data('status')->length(20)->readOnly()->inListView()->inFilter(),
                Field::column('column_break_1'),
                Field::make('opened_at', FieldType::Datetime, 'Opened')->readOnly(),
                Field::make('closed_at', FieldType::Datetime, 'Closed')->readOnly(),
                Field::make('invoice_count', FieldType::Int, 'Sales')->readOnly(),
                Field::make('total_sales', FieldType::Currency, 'Total Sales')->readOnly()->inListView(),
                Field::make('total_difference', FieldType::Currency, 'Difference')->readOnly()->inListView(),
                Field::link('company_id', 'company', 'Company')->readOnly()->inFilter(),
                Field::make('cashier_id', FieldType::Int, 'Cashier (User)')->readOnly()->hidden(),
                Field::section('counts_section', 'Cash Count'),
                Field::table('counts', 'pos_shift_count', 'Counts')
                    ->description('Opening: the money in the drawer when the shift starts. Counted: what is there when it ends. Close the shift by submitting it.'),
                Field::make('remarks', FieldType::Text, 'Remarks')->description('Explain any difference.'),
            ]));
    }
}
