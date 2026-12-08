<?php

namespace App\Http\Middleware;

use App\Auth\TwoFactor;
use App\Models\User;
use App\Security\TwoFactorPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two-factor sign-in as the company's policy asks for it (spec §4.9):
 * administrators by default, plus everyone or chosen roles. Users who must
 * use 2FA but haven't set it up are sent to set it up.
 *
 * The device-limit page and sign-out are exempt: a sign-in over the device
 * limit first frees a slot, then sets up 2FA (otherwise each page would send
 * the user to the other). Users who already use 2FA only get there after
 * passing the code challenge.
 */
class RequireTwoFactorByPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User
            || $request->routeIs('zanix.next.device-limit*', 'zanix.next.two-factor*', 'zanix.next.logout')
            || ! app(TwoFactorPolicy::class)->requiredFor($user)
            || app(TwoFactor::class)->enabled($user)) {
            return $next($request);
        }

        return redirect()->guest('/next/profile/two-factor');
    }
}
