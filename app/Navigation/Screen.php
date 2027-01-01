<?php

namespace App\Navigation;

/**
 * One screen in the sidebar (spec §4.13): where it opens, under which module,
 * with which label and icon, and its place in that module.
 */
final class Screen
{
    /**
     * @param  string  $key  e.g. "chart_of_accounts", "doctype:sales_invoice", "report:stock-balance"
     * @param  ?string  $module  a SidebarLayout module key; null: no module (the dashboard and the Desktop, first)
     * @param  ?string  $icon  e.g. "heroicon-o-squares-2x2"; screens inside a module show the module's icon
     * @param  ?string  $group  the heading it comes under in its module (SidebarLayout::GROUPS); null: no heading
     * @param  int  $sort  its place in the module, lowest first; screens with the same place keep the registry's order
     */
    public function __construct(
        public readonly string $key,
        public readonly ?string $module,
        public readonly string $label,
        public readonly ?string $icon,
        public readonly string $url,
        public readonly int $sort,
        public readonly ?string $group = null,
    ) {}
}
