<?php

namespace App\Http\Controllers\Next\Account;

use App\Frontend\ReactUrl;
use App\Updates\VersionScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** "Zanix version" (spec §4.8): anyone may look; administrators update. */
final class VersionController
{
    public function show(Request $request, VersionScreen $screen): Response
    {
        return Inertia::render('Account/Version', $screen->data(tenant(), $request->user()) + [
            'checkUrl' => ReactUrl::to('zanix-version/check', absolute: false),
            // This page shows the waiting update itself, so the prompt doesn't open over it.
            'update' => null,
        ]);
    }

    public function check(VersionScreen $screen): RedirectResponse
    {
        $screen->check(tenant())->send();

        return back();
    }
}
