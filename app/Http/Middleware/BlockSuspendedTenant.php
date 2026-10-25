<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A suspended customer is locked out of everything (spec §8.2), with the reason and who to contact. */
class BlockSuspendedTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $access = app(TenantAccess::class);
        if ($access->blocked()) {
            return $request->expectsJson()
                ? response()->json(['message' => $access->message()], 403)
                : response()->view('tenant-blocked', ['message' => $access->message()], 403);
        }

        return $next($request);
    }
}
