<?php

namespace App\Security;

use App\Models\User;

/**
 * Whether a user must use two-factor authentication (spec §4.9):
 * administrators by default, and everyone or chosen roles when the
 * company enforces it.
 */
class TwoFactorPolicy
{
    public function requiredFor(User $user, ?SecuritySettings $settings = null): bool
    {
        $settings ??= SecuritySettings::current();

        return ($user->is_admin && $settings->twoFactorForAdmins)
            || $settings->twoFactorForEveryone
            || array_intersect($user->roleIds(), $settings->twoFactorRoles) !== [];
    }
}
