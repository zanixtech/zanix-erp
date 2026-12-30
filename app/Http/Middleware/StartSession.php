<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession as BaseStartSession;

/**
 * A page loaded ahead (the mouse resting on a menu item, spec §4.14) reads the session but never writes it back:
 * it runs beside what the user is doing, and an older copy would undo a notice, an error or a sign-in saved since.
 */
class StartSession extends BaseStartSession
{
    protected function saveSession($request)
    {
        if (! $request->prefetch()) {
            parent::saveSession($request);
        }
    }
}
