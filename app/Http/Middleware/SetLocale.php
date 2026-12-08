<?php

namespace App\Http\Middleware;

use App\Frontend\Area;
use App\Models\Language;
use App\Models\PortalUser;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Closure;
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
        // Each part of Zanix has its own guard: ERP staff, Zanix staff, customer portal people.
        $user = Auth::guard(Area::of($request)->guard())->user();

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
}
