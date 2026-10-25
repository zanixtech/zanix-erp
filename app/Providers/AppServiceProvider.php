<?php

namespace App\Providers;

use App\Billing\PlanLimits;
use App\Filament\ZanixLoadingIndicator;
use App\Security\SecurityEventSubscriber;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Contracts\LoadingIndicator;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PlanLimits::class);
        //
    }

    public function boot(): void
    {
        $this->app->bind(LoadingIndicator::class, ZanixLoadingIndicator::class);

        Event::subscribe(SecurityEventSubscriber::class);

        // API: 120 requests a minute per token (per IP before authentication).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->currentAccessToken()?->id ?: $request->ip()));

        // Zanix loader kit + glue (digit normalisation, Livewire loading states). The URL's ?v= is a
        // fingerprint of these files, so browsers fetch a changed file at once instead of keeping a
        // cached copy for a week (the default version is Filament's, which doesn't change with ours).
        $files = ['zanix-loader.css', 'zanix-filament.css', 'zanix-loader.js', 'zanix-erp.js', 'pos.js', 'pos.css'];
        FilamentAsset::appVersion(substr(hash('xxh128', implode('', array_map(fn (string $f) => (string) @filemtime(resource_path("zanix/{$f}")).@filesize(resource_path("zanix/{$f}")), $files))), 0, 12));
        FilamentAsset::register([
            Css::make('zanix-loader', resource_path('zanix/zanix-loader.css')),
            Css::make('zanix-filament', resource_path('zanix/zanix-filament.css')),
            Js::make('zanix-loader', resource_path('zanix/zanix-loader.js')),
            Js::make('zanix-erp', resource_path('zanix/zanix-erp.js')),
            // The POS screen's own script and styles, loaded on that page only.
            Css::make('zanix-pos', resource_path('zanix/pos.css'))->loadedOnRequest(),
            Js::make('zanix-pos', resource_path('zanix/pos.js'))->loadedOnRequest(),
        ], 'app');
    }
}
