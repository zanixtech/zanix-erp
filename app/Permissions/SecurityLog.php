<?php

namespace App\Permissions;

use App\Models\SecurityEvent;
use App\Models\User;

/** Writes the security log: logins and permission changes (spec §4.9, §4.11). */
class SecurityLog
{
    public const ROLE_CREATED = 'role.created';

    public const ROLE_RENAMED = 'role.renamed';

    public const ROLE_DELETED = 'role.deleted';

    public const ROLE_PERMISSIONS_CHANGED = 'role.permissions_changed';

    public const USER_CREATED = 'user.created';

    public const USER_ROLES_CHANGED = 'user.roles_changed';

    public const USER_RESTRICTIONS_CHANGED = 'user.restrictions_changed';

    public const USER_ADMIN_CHANGED = 'user.admin_changed';

    public const USER_ACTIVE_CHANGED = 'user.active_changed';

    public const USER_PASSWORD_SET = 'user.password_set';

    /** @param array<string, mixed> $details */
    public function record(string $event, array $details = [], ?User $subject = null): SecurityEvent
    {
        $request = app()->runningInConsole() ? null : request();

        return SecurityEvent::query()->create([
            'event' => $event,
            'user_id' => auth()->id(),
            'subject_user_id' => $subject?->id,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 500) : null,
            'details' => $details ?: null,
        ]);
    }

    public static function describe(string $event): string
    {
        return match ($event) {
            self::ROLE_CREATED => __('Role created'),
            self::ROLE_RENAMED => __('Role renamed'),
            self::ROLE_DELETED => __('Role deleted'),
            self::ROLE_PERMISSIONS_CHANGED => __('Role permissions changed'),
            self::USER_CREATED => __('User created'),
            self::USER_ROLES_CHANGED => __('User roles changed'),
            self::USER_RESTRICTIONS_CHANGED => __('User restrictions changed'),
            self::USER_ADMIN_CHANGED => __('Administrator access changed'),
            self::USER_ACTIVE_CHANGED => __('User enabled or disabled'),
            self::USER_PASSWORD_SET => __('Password set by an administrator'),
            default => $event,
        };
    }
}
