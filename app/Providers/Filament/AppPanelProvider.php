<?php

namespace App\Providers\Filament;

use App\Filament\ZanixPanel;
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
            ->login()
            ->profile(isSimple: false)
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
            ]);
    }
}
