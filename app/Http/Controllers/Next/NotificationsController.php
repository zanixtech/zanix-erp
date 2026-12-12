<?php

namespace App\Http\Controllers\Next;

use App\Frontend\Area;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The bell (App\Frontend\Bell): mark everything read, or clear it. For the ERP and the owner portal. */
final class NotificationsController
{
    public function read(Request $request): RedirectResponse
    {
        $request->user(Area::of($request)->guard())->unreadNotifications()->update(['read_at' => now()]);

        return back();
    }

    public function clear(Request $request): RedirectResponse
    {
        $request->user(Area::of($request)->guard())->notifications()->delete();

        return back();
    }
}
