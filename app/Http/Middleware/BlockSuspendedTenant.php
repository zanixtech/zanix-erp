<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantAccess;
use App\Updates\HealthCheck;
use App\Updates\UpdateProgress;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * A suspended customer is locked out of everything (spec §8.2), with the
 * reason and who to contact; a customer being updated is paused for a
 * minute or two (spec §4.8). A pause over an hour old no longer blocks.
 */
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

        $tenant = $access->tenant();
        if ($tenant?->updating_since && Carbon::parse($tenant->updating_since)->gt(now()->subHour())
            && ! hash_equals(HealthCheck::signature($tenant), (string) $request->header(HealthCheck::HEADER))) {
            $progress = UpdateProgress::of($tenant);

            return $request->expectsJson()
                ? response()->json(['message' => __('Zanix is being updated for this company. Try again in a minute or two.'), 'progress' => $progress], 503, ['Retry-After' => '60'])
                : response()->view('tenant-updating', ['version' => $tenant->update_target, 'progress' => $progress], 503, ['Retry-After' => '60']);
        }

        return $next($request);
    }
}
