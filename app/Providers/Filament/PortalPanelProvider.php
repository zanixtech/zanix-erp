<?php

namespace App\Providers\Filament;

use App\Filament\Portal\Pages\MyInvoices;
use App\Filament\ZanixPanel;
use App\Http\Middleware\BlockSuspendedTenant;
use App\Models\PortalUser;
use Filament\Http\Middleware\Authenticate;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/**
 * The customer portal (spec §6.3): a customer's own people sign in on the
 * company's subdomain under /portal to see their invoices. No online payment.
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
            ->login()
            ->pages([MyInvoices::class])
            ->homeUrl(fn () => MyInvoices::getUrl())
            ->middleware([
                InitializeTenancyBySubdomain::class,
                PreventAccessFromCentralDomains::class,
                BlockSuspendedTenant::class,
            ], isPersistent: true)
            ->authMiddleware([Authenticate::class], isPersistent: true);
    }

    public function boot(): void
    {
        Event::listen(Login::class, function (Login $event) {
            if ($event->guard === 'portal' && $event->user instanceof PortalUser) {
                $event->user->forceFill(['last_login_at' => now()])->save();
            }
        });
    }
}
