<?php

namespace App\Demo;

use App\Models\Tenant;
use App\Models\User;

/**
 * The shared demo company behind "Try demo" (spec §9.1): anyone signs in as
 * the demo user with one click; it isn't reset automatically, the Zanix team
 * resets it from the owner portal.
 */
final class Demo
{
    public const EMAIL = 'demo@zanix.demo';

    /** Personal screens the shared demo user can't open, so no visitor locks the others out. */
    public const BLOCKED_ROUTES = ['filament.app.auth.profile', 'filament.app.pages.my-sessions', 'filament.app.pages.api-tokens',
        'filament.app.pages.approval-pin', 'filament.app.pages.telegram',
        'zanix.next.my-sessions*', 'zanix.next.api-tokens*', 'zanix.next.profile*', 'zanix.next.two-factor*', 'zanix.next.approval-pin*', 'zanix.next.telegram*'];

    public static function active(): bool
    {
        $tenant = tenant();

        return $tenant instanceof Tenant && filled(config('zanix.demo_subdomain')) && $tenant->subdomain() === config('zanix.demo_subdomain');
    }

    public static function isDemoUser(?User $user): bool
    {
        return self::active() && $user?->email === self::EMAIL;
    }
}
