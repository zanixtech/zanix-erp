<?php

namespace App\Filament;

use App\Http\Middleware\SetLocale;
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
                'primary' => self::primaryPalette(),
            ])
            ->darkMode()
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('zanix.head'))
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE, fn () => view('zanix.signed-out-message'))
            // First-paint loader only on full page loads; SPA navigations
            // (X-Livewire-Navigate) show the loader from zanix-erp.js instead.
            ->renderHook(PanelsRenderHook::BODY_START, fn () => request()->hasHeader('X-Livewire-Navigate') ? '' : view('zanix.page-loader'))
            ->middleware([...self::webMiddleware(), SetLocale::class], isPersistent: true);
    }

    /**
     * Filament's generated palette uses fixed lightness per shade, so its 600
     * (buttons) would be lighter than Zanix Red and fail the white-text
     * contrast check (button hover uses 500, so it must pass too). Pin 600
     * to Zanix Red and 800 to Deep Red; the other
     * shades keep Filament's scale in the brand hue.
     *
     * @return array<int, string>
     */
    public static function primaryPalette(): array
    {
        $palette = Color::hex(config('zanix.colors.red'));
        $palette[500] = 'oklch(0.575 0.2 22.3)'; // button hover: lighter, still passes white-text contrast
        $palette[600] = Color::convertToOklch(config('zanix.colors.red'));
        $palette[700] = 'oklch(0.47 0.18 22.3)';
        $palette[800] = Color::convertToOklch(config('zanix.colors.deep_red'));

        return $palette;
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
