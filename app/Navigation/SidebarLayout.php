<?php

namespace App\Navigation;

use App\Models\DocType;
use App\Models\User;

/**
 * The sidebar (spec §4.13): modules in a standard order, most used first, each
 * with its icon; every user can drag the modules into their own order, kept in
 * users.sidebar. Inside a module, everyday documents come before records and setup.
 */
final class SidebarLayout
{
    /** Module key => icon, in the standard order. */
    public const MODULES = [
        'selling' => 'heroicon-o-shopping-bag',
        'pos' => 'heroicon-o-shopping-cart',
        'stock' => 'heroicon-o-cube',
        'items' => 'heroicon-o-tag',
        'buying' => 'heroicon-o-truck',
        'accounting' => 'heroicon-o-banknotes',
        'crm' => 'heroicon-o-user-group',
        'reports' => 'heroicon-o-chart-bar',
        'setup' => 'heroicon-o-building-office-2',
        'settings' => 'heroicon-o-cog-6-tooth',
        'users' => 'heroicon-o-shield-check',
    ];

    /**
     * Doc types shown in another module than their own (Aga, 2026-12-22): everything about
     * items in one place. Only the sidebar moves; their module still decides plans and permissions.
     */
    public const SHOWN_IN = [
        'item' => 'items', 'item_group' => 'items', 'item_attribute' => 'items', 'brand' => 'items', 'uom' => 'items',
        'item_price' => 'items', 'price_list' => 'items', 'pricing_rule' => 'items',
        'product_bundle' => 'items',
    ];

    /** For modules added later without their own icon. */
    public const DEFAULT_ICON = 'heroicon-o-squares-2x2';

    /** Inside each module: everyday documents first, then records, then setup. Doc types and pages not listed come last. */
    private const ITEMS = [
        // Selling
        'sales_invoice', 'quotation', 'sales_order', 'delivery_note', 'sales_return', 'customer', 'customer_visit',
        'sales_person', 'loyalty_program', 'referral_code', 'referral_reward', 'customer_portal', 'customer_group', 'territory',
        // POS
        'pos', 'pos_shift', 'pos_holds', 'pos_profile',
        // Stock
        'stock_entry', 'stock_reconciliation', 'warehouse', 'batch', 'serial_no', 'landed_cost_voucher',
        // Items
        'item', 'item_price', 'price_list', 'pricing_rule', 'product_bundle', 'item_group', 'item_attribute', 'brand', 'uom',
        // Buying
        'purchase_invoice', 'purchase_order', 'purchase_receipt', 'purchase_request', 'purchase_return', 'supplier', 'supplier_group',
        // Accounting
        'payment_entry', 'invoice_discount', 'customer_adjustment', 'customer_balance_transfer', 'journal_entry', 'chart_of_accounts', 'report:general-ledger', 'cheque', 'bank_statement', 'petty_cash_voucher', 'petty_cash_box',
        'currency_exchange', 'asset', 'asset_category', 'budget', 'partner', 'payment_method', 'tax_template', 'item_tax_template',
        'tax_withholding_category', 'payment_terms_template', 'cost_center', 'fiscal_year', 'year_closing',
        // CRM
        'crm_pipeline', 'lead',
        // Setup
        'company', 'branch', 'currency', 'auto_repeat',
    ];

    public static function label(string $module): string
    {
        return match ($module) {
            'reports' => __('Reports'),
            'settings' => __('Settings'),
            'users' => __('Users and permissions'),
            default => DocType::moduleLabel($module),
        };
    }

    /** The module a doc type is shown in: its own, or the one SHOWN_IN puts it in. */
    public static function moduleOf(DocType $docType): string
    {
        return self::SHOWN_IN[$docType->name] ?? (string) $docType->module;
    }

    public static function icon(string $module): string
    {
        return self::MODULES[$module] ?? self::DEFAULT_ICON;
    }

    /** @return list<string> module keys: the user's order, then any module they haven't placed (e.g. new in an update) in the standard order */
    public static function order(?User $user): array
    {
        $mine = array_values(array_intersect($user?->sidebar['order'] ?? [], array_keys(self::MODULES)));

        return [...$mine, ...array_values(array_diff(array_keys(self::MODULES), $mine))];
    }

    /** Position of a doc type or page inside its module. */
    public static function itemSort(string $name): int
    {
        $position = array_search($name, self::ITEMS, true);

        return $position === false ? 1000 : $position;
    }
}
