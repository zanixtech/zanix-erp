<?php

namespace App\Http\Controllers;

use App\Updates\Releases;
use App\Updates\UpdateLauncher;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** The tenant administrator's answer to the update popup (spec §4.8). */
class UpdateController
{
    /** Shown again after the next sign-in (the session remembers "later"). */
    public const LATER = 'zanix_update_later';

    public function start(Request $request, Releases $releases, UpdateLauncher $launcher): RedirectResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $pending = $releases->pendingFor(tenant());
        if (! $pending) {
            return redirect()->to(filament()->getPanel('app')->getUrl());
        }

        try {
            $launcher->start(tenant(), $pending['release'], $request->user()->email);
        } catch (RuntimeException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();
        }

        return redirect()->to(filament()->getPanel('app')->getUrl());
    }

    public function later(Request $request, Releases $releases): RedirectResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $request->session()->put(self::LATER, $releases->pendingFor(tenant())['release']->version ?? null);

        return back();
    }
}
