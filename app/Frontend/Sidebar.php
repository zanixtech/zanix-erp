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
     * @return list<array{key: string, label: string, icon: ?string, items: list<array{label: string, url: string, icon: ?string, active: bool}>}>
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
                'icon' => isset(SidebarLayout::MODULES[$module]) ? self::icon(SidebarLayout::icon($module)) : null,
                'items' => array_map(fn (Screen $screen) => [
                    'label' => $screen->label,
                    'url' => $screen->url,
                    'icon' => self::icon($screen->icon),
                    'active' => rtrim($screen->url, '/') === rtrim($currentUrl, '/'),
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
            'url' => $screen->url,
            'icon' => self::icon($screen->icon),
            'active' => rtrim((string) parse_url($screen->url, PHP_URL_PATH), '/') === rtrim((string) parse_url($currentUrl, PHP_URL_PATH), '/'),
        ], Screens::owner($user instanceof OwnerUser ? $user : null));

        return $items === [] ? [] : [['key' => 'general', 'label' => '', 'icon' => null, 'items' => $items]];
    }

    /** "heroicon-o-shopping-bag" → "shopping-bag"; the React side has the same outline icons. */
    public static function icon(mixed $icon): ?string
    {
        return is_string($icon) && str_starts_with($icon, 'heroicon-o-') ? substr($icon, strlen('heroicon-o-')) : null;
    }
}
