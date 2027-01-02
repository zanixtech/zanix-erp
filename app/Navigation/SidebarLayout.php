<?php

namespace App\Navigation;

use App\Models\DocType;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * The sidebar (spec §4.13): modules under Trade and Business, settings last, in a standard order, each
 * with its icon; every user can put a part's modules in their own order, kept in
 * users.sidebar. Inside a module, everyday documents come before records and setup.
 */
final class SidebarLayout
{
    /** Module key => icon, in the standard order. */
    public const MODULES = [
        'selling' => 'heroicon-o-shopping-bag',
        'pos' => 'heroicon-o-shopping-cart',
        'buying' => 'heroicon-o-truck',
        'stock' => 'heroicon-o-cube',
        'items' => 'heroicon-o-tag',
        'accounting' => 'heroicon-o-banknotes',
        'crm' => 'heroicon-o-user-group',
        'reports' => 'heroicon-o-chart-bar',
        'settings' => 'heroicon-o-adjustments-horizontal',
    ];

    /** The parts of the sidebar (Aga's design, 2027-01-01); modules in neither (Settings and users) come last, without a heading. */
    public const SECTIONS = [
        'trade' => ['selling', 'pos', 'buying', 'stock', 'items'],
        'business' => ['accounting', 'crm', 'reports'],
    ];

    /** Modules shown together as "Settings and users", each under its own heading there. */
    private const TOGETHER = ['setup' => 'settings', 'users' => 'settings'];

    /** Headings inside the long modules, in order; what none of them names comes under the last. */
    private const GROUPS = [
        'accounting' => [
            'daily' => ['payment_entry', 'journal_entry', 'cheque', 'invoice_discount', 'customer_adjustment', 'customer_balance_transfer', 'petty_cash_voucher'],
            'cash' => ['bank_statement', 'petty_cash_box', 'currency_exchange'],
            'books' => ['report:general-ledger', 'chart_of_accounts', 'budget', 'asset', 'partner', 'year_closing'],
            'setup' => [],
        ],
        'reports' => [
            'financial' => ['income-statement', 'balance-sheet', 'trial-balance', 'iraqi-statements', 'budget-vs-actual', 'bank-reconciliation', 'petty-cash', 'asset-register'],
            'parties' => ['accounts-receivable', 'accounts-payable', 'late-payers', 'customer-statement', 'customer-ledger-summary', 'linked-party-balances', 'crm-leads'],
            'sales' => ['sales-and-discounts', 'sales-by-territory', 'sales-commission', 'van-sales', 'free-items', 'loyalty-points', 'referrals'],
            'pos' => ['pos-shifts', 'pos-review'],
            'stock' => ['stock-balance', 'stock-ledger', 'goods-in-transit', 'batch-balance'],
            'other' => [],
        ],
        'settings' => ['setup' => [], 'settings' => [], 'users' => []],
    ];

    /** The screens a module's card on All apps shows before it is opened; other modules show their first ones. */
    public const FRONT = [
        'selling' => ['sales_invoice', 'quotation', 'sales_order', 'customer'],
        'buying' => ['purchase_invoice', 'purchase_order', 'purchase_receipt', 'supplier'],
        'accounting' => ['payment_entry', 'journal_entry', 'report:general-ledger', 'chart_of_accounts'],
        'reports' => ['report:income-statement', 'report:balance-sheet', 'report:accounts-receivable', 'report:stock-balance'],
        'settings' => ['company', 'users', 'roles', 'print_formats'],
    ];

    /** What a long module shows in the sidebar before "more" (Aga's design, 2027-01-02); other modules show everything. */
    private const SHORT = [
        'selling' => ['sales_invoice', 'quotation', 'sales_order', 'delivery_note', 'sales_return', 'customer'],
        'items' => ['item', 'item_price', 'price_list', 'pricing_rule', 'product_bundle'],
        'accounting' => ['payment_entry', 'journal_entry', 'cheque', 'bank_statement', 'report:general-ledger', 'chart_of_accounts'],
        'reports' => ['report:income-statement', 'report:balance-sheet', 'report:accounts-receivable', 'report:accounts-payable', 'report:sales-and-discounts', 'report:stock-balance'],
        'settings' => ['company', 'users', 'roles', 'print_formats'],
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
            'settings' => __('Settings and users'),
            default => DocType::moduleLabel($module),
        };
    }

    /** The module a doc type is shown in: its own, or the one SHOWN_IN puts it in. */
    public static function moduleOf(DocType $docType): string
    {
        return self::shownIn(self::SHOWN_IN[$docType->name] ?? (string) $docType->module);
    }

    public static function shownIn(string $module): string
    {
        return self::TOGETHER[$module] ?? $module;
    }

    public static function sectionOf(string $module): ?string
    {
        foreach (self::SECTIONS as $section => $modules) {
            if (in_array($module, $modules, true)) {
                return $section;
            }
        }

        return null;
    }

    public static function sectionLabel(?string $section): string
    {
        return match ($section) {
            'trade' => __('Trade'),
            'business' => __('Business'),
            default => '',
        };
    }

    /**
     * The heading a screen comes under, in its module.
     *
     * @param  string  $module  the screen's own module, before it is shown together with others
     * @param  string  $name  a doc type, a page or a report ("report:stock-balance")
     */
    public static function groupOf(string $module, string $name): ?string
    {
        $shown = self::shownIn($module);
        if ($shown === 'settings') {
            return $module;
        }
        $groups = self::GROUPS[$shown] ?? [];
        foreach ($groups as $group => $names) {
            if (in_array($shown === 'reports' ? Str::after($name, 'report:') : $name, $names, true)) {
                return $group;
            }
        }

        return array_key_last($groups);
    }

    /** A heading's place in its module, top first. */
    public static function groupSort(string $module, ?string $group): int
    {
        return (int) array_search($group, array_keys(self::GROUPS[$module] ?? []), true);
    }

    public static function groupLabel(?string $group): ?string
    {
        return match ($group) {
            'daily' => __('Daily work'),
            'cash' => __('Cash and bank'),
            'books' => __('Books and assets'),
            'setup' => __('Setup'),
            'financial' => __('Financial'),
            'parties' => __('Customers and suppliers'),
            'sales' => __('Sales'),
            'pos' => __('POS'),
            'stock' => __('Stock'),
            'settings' => __('Settings'),
            'users' => __('Users and permissions'),
            'other' => __('Other'),
            default => null,
        };
    }

    /** A screen's place among those a long module shows first; null: under "more". */
    public static function shortSort(string $module, string $name): ?int
    {
        $place = array_search($name, self::SHORT[$module] ?? [$name], true);

        return $place === false ? null : $place;
    }

    public static function icon(string $module): string
    {
        return self::MODULES[$module] ?? self::DEFAULT_ICON;
    }

    /** @return list<string> module keys, Trade first and settings last: in each part the user's order, then any module they haven't placed (e.g. new in an update) in the standard order */
    public static function order(?User $user): array
    {
        $mine = array_values(array_intersect($user?->sidebar['order'] ?? [], array_keys(self::MODULES)));

        $all = collect([...$mine, ...array_diff(array_keys(self::MODULES), $mine)]);
        $sections = [...array_keys(self::SECTIONS), null];

        return $all->sortBy(fn (string $module) => array_search(self::sectionOf($module), $sections, true))->values()->all();
    }

    /** Position of a doc type or page inside its module. */
    public static function itemSort(string $name): int
    {
        $position = array_search($name, self::ITEMS, true);

        return $position === false ? 1000 : $position;
    }
}
