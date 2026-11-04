<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Navigation\SidebarLayout;
use Closure;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The sidebar modules, with their icons, in the signed-in user's order (spec §4.13). */
class ApplySidebarLayout
{
    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getCurrentPanel();
        $user = $request->user();

        if ($panel) {
            // Filament appends groups and keeps the first position of a group, so start from none: the order is this user's.
            (fn () => $this->navigationGroups = [])->call($panel);
            $panel->navigationGroups(SidebarLayout::groups($user instanceof User ? $user : null));
            app()->forgetInstance(NavigationManager::class); // rebuilt from these groups
        }

        return $next($request);
    }
}
