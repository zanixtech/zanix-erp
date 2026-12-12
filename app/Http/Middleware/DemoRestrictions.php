<?php

namespace App\Http\Middleware;

use App\Demo\Demo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** In the shared demo, the demo user's personal screens (password, devices, tokens, PIN, Telegram) are closed. */
class DemoRestrictions
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Demo::isDemoUser(Auth::guard('web')->user()) && $request->routeIs(...Demo::BLOCKED_ROUTES)) {
            abort(403, __('This isn\'t available in the shared demo. Start your own free trial to use it.'));
        }

        return $next($request);
    }
}
