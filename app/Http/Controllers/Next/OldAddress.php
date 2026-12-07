<?php

namespace App\Http\Controllers\Next;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Screens that moved to React (spec §3) keep their old addresses working, from
 * bookmarks, saved shortcuts and old notifications: they move to /next with
 * the same path and query (App\Filament\MovedToReact). Temporary redirects,
 * so browsers don't keep them.
 */
final class OldAddress
{
    public function __invoke(Request $request): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect()->to(rtrim('/next/'.ltrim($request->getPathInfo(), '/'), '/').($query ? '?'.$query : ''));
    }
}
