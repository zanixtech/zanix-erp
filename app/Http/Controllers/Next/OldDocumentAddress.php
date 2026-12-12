<?php

namespace App\Http\Controllers\Next;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Documents open on the React screens (spec §3, phase 3). The old addresses
 * (/d/{doctype}, /d/{doctype}/new, /d/{doctype}/{id}) still work, from
 * bookmarks, saved shortcuts and old notifications: they move to /next with
 * the same path and query. Temporary redirects, so browsers don't keep them.
 */
final class OldDocumentAddress
{
    public function __invoke(Request $request): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect()->to('/next/'.ltrim($request->getPathInfo(), '/').($query ? '?'.$query : ''));
    }
}
