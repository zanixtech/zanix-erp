<?php

namespace App\Frontend;

use App\Models\OwnerUser;
use App\Models\User;
use App\Navigation\Screen;
use App\Navigation\Screens;
use App\Navigation\SidebarLayout;
use Illuminate\Support\Str;

/**
 * The sidebar for the React screens (spec §4.13): the modules in the user's
 * order, each with the screens, document lists and reports the user may open
 * (App\Navigation\Screens), everyday documents on top.
 */
final class Sidebar
{
    /**
     * @return list<array{key: string, label: string, section: string, icon: ?string, items: list<array{label: string, url: string, icon: ?string, group: ?string, short: ?int, active: bool}>}>
     */
    public static function for(User $user, string $currentUrl): array
    {
        return collect(Screens::byModule($user))
            ->map(fn (array $screens, string $module) => [
                // Screens in no module (the dashboard) come first, without a heading.
                'key' => match (true) {
                    $module === '' => 'general',
                    isset(SidebarLayout::MODULES[$module]) => $module,
                    default => Str::slug(SidebarLayout::label($module)),
                },
                'label' => $module === '' ? '' : SidebarLayout::label($module),
                'section' => SidebarLayout::sectionLabel(SidebarLayout::sectionOf($module)),
                'icon' => isset(SidebarLayout::MODULES[$module]) ? self::icon(SidebarLayout::icon($module)) : null,
                'items' => array_map(fn (Screen $screen) => [
                    'label' => $screen->label,
                    'url' => self::link($screen->url, $currentUrl),
                    'icon' => self::icon($screen->icon),
                    'group' => SidebarLayout::groupLabel($screen->group),
                    'short' => SidebarLayout::shortSort($module, Str::after($screen->key, 'doctype:')),
                    'active' => self::isCurrent($screen->url, $currentUrl),
                ], $screens),
            ])
            ->values()->all();
    }

    /**
     * The owner portal's sidebar (spec §8): one list, the screens the signed-in
     * member of Zanix staff may open (their role decides).
     *
     * @return list<array{key: string, label: string, icon: ?string, items: list<array{label: string, url: string, icon: ?string, active: bool}>}>
     */
    public static function forOwner(string $currentUrl): array
    {
        $user = auth('owner')->user();
        $items = array_map(fn (Screen $screen) => [
            'label' => $screen->label,
            'url' => self::link($screen->url, $currentUrl),
            'icon' => self::icon($screen->icon),
            'active' => self::isCurrent($screen->url, $currentUrl),
        ], Screens::owner($user instanceof OwnerUser ? $user : null));

        return $items === [] ? [] : [['key' => 'general', 'label' => '', 'section' => '', 'icon' => null, 'items' => $items]];
    }

    /**
     * A screen on the same site as the current page is linked by its path, so
     * the browser stays on the address the person opened (its port included)
     * and the screens change in place; a screen elsewhere keeps its full address.
     */
    public static function link(string $url, string $currentUrl): string
    {
        if (parse_url($url, PHP_URL_HOST) !== parse_url($currentUrl, PHP_URL_HOST)) {
            return $url;
        }

        $query = parse_url($url, PHP_URL_QUERY);

        return ((string) parse_url($url, PHP_URL_PATH) ?: '/').($query ? '?'.$query : '');
    }

    private static function isCurrent(string $url, string $currentUrl): bool
    {
        return parse_url($url, PHP_URL_HOST) === parse_url($currentUrl, PHP_URL_HOST)
            && self::covers(rtrim((string) parse_url($url, PHP_URL_PATH), '/'), rtrim((string) parse_url($currentUrl, PHP_URL_PATH), '/'));
    }

    /** A document belongs to its list: "Sales Invoice" stays marked while one of them is open. */
    private static function covers(string $path, string $current): bool
    {
        return $path === $current || (str_starts_with($path, '/next/d/') && str_starts_with($current, $path.'/'));
    }

    /** "heroicon-o-shopping-bag" → "shopping-bag"; the React side has the same outline icons. */
    public static function icon(mixed $icon): ?string
    {
        return is_string($icon) && str_starts_with($icon, 'heroicon-o-') ? substr($icon, strlen('heroicon-o-')) : null;
    }
}
