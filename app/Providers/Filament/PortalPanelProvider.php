<?php

namespace App\Providers\Filament;

use App\Filament\Portal\Pages\MyInvoices;
use App\Filament\ZanixPanel;
use App\Http\Middleware\BlockSuspendedTenant;
use Filament\Panel;
use Filament\PanelProvider;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/**
 * The customer portal (spec §6.3): a customer's own people sign in on the
 * company's subdomain under /portal to see their invoices. No online payment.
 * The screens moved to React (/next/portal, spec §3); this panel only keeps
 * the old address redirecting until Filament is removed (phase 6).
 */
class PortalPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return ZanixPanel::configure($panel)
            ->id('portal')
            ->path('portal')
            ->domain('{subdomain}.'.config('zanix.domain'))
            ->authGuard('portal')
            ->pages([MyInvoices::class])
            ->homeUrl(fn () => MyInvoices::getUrl())
            ->middleware([
                InitializeTenancyBySubdomain::class,
                PreventAccessFromCentralDomains::class,
                BlockSuspendedTenant::class,
            ], isPersistent: true);
    }
}
