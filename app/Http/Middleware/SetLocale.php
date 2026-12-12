<?php

namespace App\Http\Middleware;

use App\Models\Language;
use App\Models\PortalUser;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Each user works in their own language (spec §4.3): the user's choice, else
 * the company's default language, else English. Only enabled languages.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        // Customer portal people sign in on their own guard; everyone else through the panel's.
        $user = self::isPortal($request) ? Auth::guard('portal')->user() : Filament::auth()->user();

        $candidates = [
            $user instanceof User || $user instanceof PortalUser ? $user->locale : null,
            tenancy()->initialized ? Setting::get('default_locale') : null,
            config('app.locale'),
        ];

        foreach ($candidates as $locale) {
            if (Language::isEnabled($locale)) {
                app()->setLocale($locale);
                Carbon::setLocale($locale);
                break;
            }
        }

        return $next($request);
    }

    public static function isPortal(Request $request): bool
    {
        return $request->is('portal', 'portal/*', 'next/portal', 'next/portal/*');
    }
}
