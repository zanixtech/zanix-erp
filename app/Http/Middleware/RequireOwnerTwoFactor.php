<?php

namespace App\Http\Middleware;

use App\Auth\TwoFactor;
use App\Models\OwnerUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zanix staff must use two-factor sign-in (spec §4.9) and must be active
 * (spec §8.7). Without two-factor they are sent to set it up first; setting
 * it up and signing out stay open. Used on the React screens and on the
 * owner panel's remaining Filament screens.
 */
class RequireOwnerTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $owner = Auth::guard('owner')->user();

        if (! $owner instanceof OwnerUser) {
            return $next($request);
        }

        abort_unless($owner->is_active, 403, __('Your access to the owner portal is turned off. Ask the owner to turn it on again.'));

        if ($request->routeIs('zanix.owner.two-factor*', 'zanix.owner.logout', 'filament.owner.auth.logout') || app(TwoFactor::class)->enabled($owner)) {
            return $next($request);
        }

        return redirect()->guest('/next/'.config('zanix.owner_path').'/profile/two-factor');
    }
}
