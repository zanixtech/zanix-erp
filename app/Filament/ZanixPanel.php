<?php

namespace App\Filament;

use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Settings shared by every Zanix panel: Zanix Red as the primary colour on
 * Filament's default theme, the Zanix mark and favicons, and the loader kit
 * (spec §3, §4.14).
 */
final class ZanixPanel
{
    public static function configure(Panel $panel): Panel
    {
        return $panel
            ->brandName('Zanix ERP')
            ->brandLogo(fn () => view('filament.brand-logo'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            ->colors([
                'primary' => Color::hex(config('zanix.colors.red')),
            ])
            ->darkMode()
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('zanix.head'))
            // First-paint loader only on full page loads; SPA navigations
            // (X-Livewire-Navigate) show the loader from zanix-erp.js instead.
            ->renderHook(PanelsRenderHook::BODY_START, fn () => request()->hasHeader('X-Livewire-Navigate') ? '' : view('zanix.page-loader'))
            ->middleware(self::webMiddleware());
    }

    /** @return array<class-string> */
    public static function webMiddleware(): array
    {
        return [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            AuthenticateSession::class,
            ShareErrorsFromSession::class,
            PreventRequestForgery::class,
            SubstituteBindings::class,
            DisableBladeIconComponents::class,
            DispatchServingFilamentEvent::class,
        ];
    }
}
