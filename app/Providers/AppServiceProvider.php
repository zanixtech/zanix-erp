<?php

namespace App\Providers;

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
        //
    }

    public function boot(): void
    {
        $this->app->bind(LoadingIndicator::class, ZanixLoadingIndicator::class);

        Event::subscribe(SecurityEventSubscriber::class);

        // API: 120 requests a minute per token (per IP before authentication).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->currentAccessToken()?->id ?: $request->ip()));

        // Zanix loader kit + glue (digit normalisation, Livewire loading states).
        FilamentAsset::register([
            Css::make('zanix-loader', resource_path('zanix/zanix-loader.css')),
            Css::make('zanix-filament', resource_path('zanix/zanix-filament.css')),
            Js::make('zanix-loader', resource_path('zanix/zanix-loader.js')),
            Js::make('zanix-erp', resource_path('zanix/zanix-erp.js')),
        ], 'zanix');
    }
}
