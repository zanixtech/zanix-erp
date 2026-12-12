<?php

namespace App\Frontend;

use App\Models\User;
use App\Navigation\SidebarLayout;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Illuminate\Support\Str;

/**
 * The sidebar for the React screens (spec §4.13): the same modules, items,
 * permissions and per-user order as the Filament sidebar, read from the ERP
 * panel's navigation.
 *
 * A bridge while both front ends run side by side: when the last Filament
 * page moves to React, the items come from the metadata and the screens'
 * own definitions instead, and this class stops asking Filament.
 */
final class Sidebar
{
    /**
     * @return list<array{key: string, label: string, icon: ?string, items: list<array{label: string, url: string, icon: ?string, active: bool}>}>
     */
    public static function for(User $user, string $currentUrl): array
    {
        $panel = Filament::getPanel('app');
        Filament::setCurrentPanel($panel);
        (fn () => $this->navigationGroups = [])->call($panel);
        $panel->navigationGroups(SidebarLayout::groups($user));
        app()->forgetInstance(NavigationManager::class);

        $modules = collect(SidebarLayout::order($user))->mapWithKeys(fn (string $module) => [SidebarLayout::label($module) => $module]);

        return collect(Filament::getNavigation())
            ->map(fn (NavigationGroup $group) => [
                // Screens in no module (the dashboard) come first, without a heading.
                'key' => blank($group->getLabel()) ? 'general' : (string) ($modules[$group->getLabel()] ?? Str::slug((string) $group->getLabel())),
                'label' => (string) ($group->getLabel() ?? ''),
                'icon' => self::icon($group->getIcon()),
                'items' => collect($group->getItems())
                    ->filter(fn (NavigationItem $item) => $item->isVisible())
                    ->map(fn (NavigationItem $item) => [
                        'label' => (string) $item->getLabel(),
                        'url' => $url = self::onReact((string) $item->getUrl()),
                        'icon' => self::icon($item->getIcon()),
                        'active' => rtrim($url, '/') === rtrim($currentUrl, '/'),
                    ])->values()->all(),
            ])
            ->filter(fn (array $group) => $group['items'] !== [])
            ->values()->all();
    }

    /**
     * The owner portal's sidebar (spec §8): one list, the screens the signed-in
     * member of Zanix staff may open (their role decides), from the owner panel's
     * navigation. Screens on React open there; the rest open on Filament.
     *
     * @return list<array{key: string, label: string, icon: ?string, items: list<array{label: string, url: string, icon: ?string, active: bool}>}>
     */
    public static function forOwner(string $currentUrl): array
    {
        Filament::setCurrentPanel(Filament::getPanel('owner'));
        app()->forgetInstance(NavigationManager::class);

        $items = collect(Filament::getNavigation())
            ->flatMap(fn (NavigationGroup $group) => $group->getItems())
            ->filter(fn (NavigationItem $item) => $item->isVisible())
            ->map(fn (NavigationItem $item) => [
                'label' => (string) $item->getLabel(),
                'url' => $url = (string) $item->getUrl(),
                'icon' => self::icon($item->getIcon()),
                'active' => rtrim((string) parse_url($url, PHP_URL_PATH), '/') === rtrim((string) parse_url($currentUrl, PHP_URL_PATH), '/'),
            ])->values()->all();

        return $items === [] ? [] : [['key' => 'general', 'label' => '', 'icon' => null, 'items' => $items]];
    }

    /** Screens already on React open there; the rest open on the current interface. */
    private static function onReact(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return preg_match('#^/(reports/[a-z0-9-]+|d/[a-z0-9_]+)$#', $path) ? str_replace($path, '/next'.$path, $url) : $url;
    }

    /** "heroicon-o-shopping-bag" → "shopping-bag"; the React side has the same outline icons. */
    public static function icon(mixed $icon): ?string
    {
        return is_string($icon) && str_starts_with($icon, 'heroicon-o-') ? substr($icon, strlen('heroicon-o-')) : null;
    }
}
