<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** www.<domain> → the apex, before the tenant panel treats "www" as a company. */
class RedirectWww
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->host() === 'www.'.config('zanix.domain')) {
            return redirect(config('zanix.scheme').'://'.config('zanix.domain').$request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
