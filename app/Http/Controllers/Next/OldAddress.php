<?php

namespace App\Http\Controllers\Next;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The addresses of the old screens (before the React ones, spec §3) keep
 * working, from bookmarks, saved shortcuts and old notifications: most moved
 * to /next with the same path; a route can name another place with
 * ->defaults('to', '/next/...'). The query is kept. Temporary redirects, so
 * browsers don't keep them. Signing in is the React screen's business.
 */
final class OldAddress
{
    public function __invoke(Request $request): RedirectResponse
    {
        $to = $request->route()?->defaults['to'] ?? rtrim('/next/'.ltrim($request->getPathInfo(), '/'), '/');
        $query = $request->getQueryString();

        return redirect()->to($to.($query ? '?'.$query : ''));
    }
}
