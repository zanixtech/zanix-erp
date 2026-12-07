<?php

namespace App\Http\Middleware;

use App\Filament\App\Pages\Security\DeviceLimit;
use App\Models\User;
use App\Security\TwoFactorPolicy;
use Closure;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replaces Filament's "MFA required for everyone" check with the company's
 * policy (spec §4.9): administrators by default, plus everyone or chosen
 * roles. Users who must use 2FA but haven't set it up are sent to set it up.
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
        $user = Filament::auth()->user();

        if (! $user instanceof User
            || $request->routeIs(DeviceLimit::getRouteName(), 'zanix.next.device-limit*', 'filament.*.auth.logout')
            || ! app(TwoFactorPolicy::class)->requiredFor($user)
            || MultiFactorChallenge::make()->hasEnabledProviders($user)) {
            return $next($request);
        }

        return redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
    }
}
