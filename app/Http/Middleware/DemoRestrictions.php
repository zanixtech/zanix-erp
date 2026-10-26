<?php

namespace App\Http\Middleware;

use App\Demo\Demo;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** In the shared demo, the demo user's personal screens (password, devices, tokens, PIN, Telegram) are closed. */
class DemoRestrictions
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Demo::isDemoUser(Filament::auth()->user()) && $request->routeIs(...Demo::BLOCKED_ROUTES)) {
            abort(403, __('This isn\'t available in the shared demo. Start your own free trial to use it.'));
        }

        return $next($request);
    }
}
