<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * React screens run beside the Filament ERP panel: the panel's own checks
 * (2FA required by policy, demo restrictions) and its sign-in pages work
 * from the current panel, so React routes set it to the ERP's.
 */
class UseAppPanel
{
    public function handle(Request $request, Closure $next): Response
    {
        Filament::setCurrentPanel('app');

        return $next($request);
    }
}
