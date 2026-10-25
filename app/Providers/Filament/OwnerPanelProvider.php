<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\ZanixPanel;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;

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
            ->login(Login::class)
            // All Zanix staff must use 2FA (spec §4.9: support staff must use 2FA).
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()->brandName('Zanix Owner Portal')], isRequired: true)
            ->profile(isSimple: false)
            ->spa()
            ->databaseNotifications()
            ->discoverResources(in: app_path('Filament/Owner/Resources'), for: 'App\Filament\Owner\Resources')
            ->discoverPages(in: app_path('Filament/Owner/Pages'), for: 'App\Filament\Owner\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Owner/Widgets'), for: 'App\Filament\Owner\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
