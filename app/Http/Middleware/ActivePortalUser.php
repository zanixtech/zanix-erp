<?php

namespace App\Http\Middleware;

use App\Models\PortalUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Someone a company disabled on the customer portal (spec §6.3) is stopped at once, even while signed in. */
class ActivePortalUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $person = Auth::guard('portal')->user();
        abort_unless($person instanceof PortalUser && self::allowed($person), 403, __('Your access to the customer portal is turned off. Ask the company to turn it on again.'));

        return $next($request);
    }

    public static function allowed(PortalUser $person): bool
    {
        return $person->is_active && $person->password !== null;
    }
}
