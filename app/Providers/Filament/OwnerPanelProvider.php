<?php

namespace App\Providers\Filament;

use App\Filament\Owner\Pages\Home;
use App\Filament\ZanixPanel;
use App\Http\Middleware\RequireOwnerTwoFactor;
use Filament\Http\Middleware\Authenticate;
use Filament\Panel;
use Filament\PanelProvider;

/** Zanix staff portal on the main domain (spec §8). */
class OwnerPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return ZanixPanel::configure($panel)
            ->id('owner')
            ->path(config('zanix.owner_path'))
            ->domain(config('zanix.domain'))
            ->authGuard('owner')
            ->authPasswordBroker('owner_users')
            // Sign-in, profile and two-factor are React screens (/next/owner/login, spec §3); all Zanix
            // staff must use two-factor (spec §4.9), checked by RequireOwnerTwoFactor here too.
            ->spa()
            ->databaseNotifications()
            ->discoverResources(in: app_path('Filament/Owner/Resources'), for: 'App\Filament\Owner\Resources')
            ->discoverPages(in: app_path('Filament/Owner/Pages'), for: 'App\Filament\Owner\Pages')
            ->pages([
                Home::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Owner/Widgets'), for: 'App\Filament\Owner\Widgets')
            ->authMiddleware([
                Authenticate::class,
                RequireOwnerTwoFactor::class,
            ]);
    }
}
