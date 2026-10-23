<?php

namespace App\Providers\Filament;

use App\Filament\App\Pages\Security\MySessions;
use App\Filament\Auth\Login;
use App\Filament\ZanixPanel;
use App\Http\Middleware\EnforceSessionSecurity;
use App\Http\Middleware\RequireTwoFactorByPolicy;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/** The ERP itself, served on each tenant's subdomain (spec §4.1). */
class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return ZanixPanel::configure($panel)
            ->default()
            ->id('app')
            ->path('')
            ->domain('{subdomain}.'.config('zanix.domain'))
            ->login(Login::class)
            ->profile(isSimple: false)
            // Who must use 2FA is decided per user by RequireTwoFactorByPolicy (spec §4.9).
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()->brandName('Zanix ERP')], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(RequireTwoFactorByPolicy::class)
            ->databaseNotifications()
            ->userMenuItems([
                Action::make('mySessions')->label(fn () => __('Where you\'re signed in'))
                    ->icon('heroicon-o-computer-desktop')
                    ->url(fn () => MySessions::getUrl()),
            ])
            ->spa()
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\Filament\App\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\Filament\App\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\Filament\App\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                InitializeTenancyBySubdomain::class,
                PreventAccessFromCentralDomains::class,
            ], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
                EnforceSessionSecurity::class,
            ], isPersistent: true);
    }
}
