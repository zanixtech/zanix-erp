<?php

namespace App\Permissions;

use App\Models\SecurityEvent;
use App\Models\User;

/** Writes the security log: logins, permission changes and reopened fiscal years (spec §4.9, §4.11, §6.1). */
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

    public const LOGIN_SUCCEEDED = 'login.succeeded';

    public const LOGIN_FAILED = 'login.failed';

    public const LOGIN_LOCKED = 'login.locked';

    public const LOGIN_NEW_DEVICE = 'login.new_device';

    public const LOGOUT = 'logout';

    public const SESSION_ENDED = 'session.ended';

    public const SECURITY_SETTINGS_CHANGED = 'settings.security_changed';

    public const API_TOKEN_CREATED = 'api.token_created';

    public const API_TOKEN_REVOKED = 'api.token_revoked';

    public const FISCAL_YEAR_CLOSED = 'accounting.year_closed';

    public const FISCAL_YEAR_REOPENED = 'accounting.year_reopened';

    public const OVERRIDE_APPROVED = 'selling.override_approved';

    public const APPROVAL_PIN_SET = 'user.approval_pin_set';

    public const PRIVATE_ADDED = 'customer.private_added';

    public const PRIVATE_CHANGED = 'customer.private_changed';

    public const PRIVATE_VIEWED = 'customer.private_viewed';

    public const PRIVATE_DELETED = 'customer.private_deleted';

    /**
     * @param  array<string, mixed>  $details
     * @param  User|null  $actor  who did it; defaults to the signed-in user
     */
    public function record(string $event, array $details = [], ?User $subject = null, ?User $actor = null): SecurityEvent
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $signedIn = auth()->guard('web')->user();

        return SecurityEvent::query()->create([
            'event' => $event,
            'user_id' => $actor?->id ?? ($signedIn instanceof User ? $signedIn->id : null),
            'subject_user_id' => $subject?->id,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 500) : null,
            'details' => $details ?: null,
        ]);
    }

    /** The access changes administrators filter the log by. */
    public const FILTERABLE = [
        self::ROLE_CREATED, self::ROLE_RENAMED, self::ROLE_DELETED, self::ROLE_PERMISSIONS_CHANGED,
        self::USER_CREATED, self::USER_ROLES_CHANGED, self::USER_RESTRICTIONS_CHANGED,
        self::USER_ADMIN_CHANGED, self::USER_ACTIVE_CHANGED, self::USER_PASSWORD_SET,
        self::PRIVATE_ADDED, self::PRIVATE_CHANGED, self::PRIVATE_VIEWED, self::PRIVATE_DELETED,
    ];

    /** A short readable summary of an event's details. */
    public static function summary(?array $details): string
    {
        if (! $details) {
            return '';
        }

        if (isset($details['changes']) && is_array($details['changes'])) {
            return ($details['role'] ?? '').': '.collect($details['changes'])->map(fn ($c, $docType) => $docType.' '.
                implode(' ', [...array_map(fn ($p) => "+{$p}", $c['added'] ?? []), ...array_map(fn ($p) => "−{$p}", $c['removed'] ?? [])]))->implode('; ');
        }

        return collect($details)->map(fn ($v, $k) => $k.': '.(is_array($v) ? (implode(', ', $v) ?: '—') : (is_bool($v) ? ($v ? __('yes') : __('no')) : $v)))->implode(' · ');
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
            self::LOGIN_SUCCEEDED => __('Signed in'),
            self::LOGIN_FAILED => __('Failed sign-in'),
            self::LOGIN_LOCKED => __('Account locked after failed sign-ins'),
            self::LOGIN_NEW_DEVICE => __('Signed in from a new device'),
            self::LOGOUT => __('Signed out'),
            self::SESSION_ENDED => __('Device signed out'),
            self::SECURITY_SETTINGS_CHANGED => __('Security settings changed'),
            self::API_TOKEN_CREATED => __('API token created'),
            self::API_TOKEN_REVOKED => __('API token revoked'),
            self::FISCAL_YEAR_CLOSED => __('Fiscal year closed'),
            self::FISCAL_YEAR_REOPENED => __('Fiscal year reopened'),
            self::OVERRIDE_APPROVED => __('Manager approved a discount, credit limit or refund'),
            self::APPROVAL_PIN_SET => __('Approval PIN set'),
            self::PRIVATE_ADDED => __('Customer\'s private details added'),
            self::PRIVATE_CHANGED => __('Customer\'s private details changed'),
            self::PRIVATE_VIEWED => __('Customer\'s private details viewed'),
            self::PRIVATE_DELETED => __('Customer\'s private details deleted'),
            default => $event,
        };
    }
}
