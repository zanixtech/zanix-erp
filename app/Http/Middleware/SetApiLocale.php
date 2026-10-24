<?php

namespace App\Http\Middleware;

use App\Models\Language;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** API messages in the language the client asks for (Accept-Language), else the user's (spec §4.3, §4.10). */
class SetApiLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = collect($request->getLanguages())
            ->map(fn ($l) => strtolower(strtok(str_replace('-', '_', $l), '_')))
            ->first(fn ($l) => Language::isEnabled($l));

        $user = $request->user();
        $locale ??= $user instanceof User && Language::isEnabled($user->locale) ? $user->locale : config('app.locale');
        app()->setLocale($locale);

        return $next($request);
    }
}
