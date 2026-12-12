<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The owner portal's React screens: Filament pieces still in use (the sidebar, links to its screens) read the owner panel. */
class UseOwnerPanel
{
    public function handle(Request $request, Closure $next): Response
    {
        Filament::setCurrentPanel('owner');

        return $next($request);
    }
}
