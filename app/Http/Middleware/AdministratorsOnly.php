<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Settings screens only a company's administrators use (spec §4.11). */
class AdministratorsOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_admin, 403, __('Only administrators can open this page. Ask an administrator of your company.'));

        return $next($request);
    }
}
