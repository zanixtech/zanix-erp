<?php

namespace App\Security;

use App\Models\PortalUser;
use App\Models\User;
use App\Permissions\SecurityLog;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;

/**
 * Sign-ins and sign-outs of tenant users go to the session table and the
 * security log (spec §4.9); customer portal people keep their last sign-in.
 */
class SecurityEventSubscriber
{
    public function __construct(private readonly SessionTracker $tracker, private readonly SecurityLog $log) {}

    public function login(Login $event): void
    {
        if ($event->user instanceof User && tenancy()->initialized) {
            $this->tracker->signedIn($event->user, request());
        }

        if ($event->user instanceof PortalUser) {
            $event->user->forceFill(['last_login_at' => now()])->save();
        }
    }

    public function logout(Logout $event): void
    {
        if (! $event->user instanceof User || ! tenancy()->initialized) {
            return;
        }

        if (($session = $this->tracker->current(request())) && ! $session->revoked_at) {
            $session->update(['revoked_at' => now(), 'revoked_reason' => 'signed_out']);
        }

        $this->log->record(SecurityLog::LOGOUT, [], $event->user, $event->user);
    }

    public function subscribe(Dispatcher $events): array
    {
        return [Login::class => 'login', Logout::class => 'logout'];
    }
}
