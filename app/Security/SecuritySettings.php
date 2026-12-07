<?php

namespace App\Security;

use App\Models\Setting;
use App\Permissions\SecurityLog;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Per-tenant security choices made by an administrator (spec §4.9). */
final readonly class SecuritySettings
{
    public const KEY = 'security';

    /** Users may be signed in on at most this many devices at once (spec §4.9). */
    public const MAX_DEVICES = 2;

    /** @param list<int> $twoFactorRoles */
    public function __construct(
        public bool $twoFactorForAdmins = true,   // on by default (spec §4.9)
        public bool $twoFactorForEveryone = false,
        public array $twoFactorRoles = [],
        public int $idleTimeoutMinutes = 120,
    ) {}

    public static function current(): self
    {
        $value = (array) Setting::get(self::KEY, []);

        return new self(
            twoFactorForAdmins: (bool) ($value['two_factor_for_admins'] ?? true),
            twoFactorForEveryone: (bool) ($value['two_factor_for_everyone'] ?? false),
            twoFactorRoles: array_map('intval', $value['two_factor_roles'] ?? []),
            idleTimeoutMinutes: (int) ($value['idle_timeout_minutes'] ?? 120),
        );
    }

    /**
     * Saves what an administrator chose on the security settings screen; real changes go to the security log.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws ValidationException keyed by field
     */
    public static function change(array $state): self
    {
        Validator::make($state, [
            'two_factor_for_admins' => ['boolean'], 'two_factor_for_everyone' => ['boolean'],
            'two_factor_roles' => ['array'], 'two_factor_roles.*' => ['integer'],
            'idle_timeout_minutes' => ['required', 'integer', 'between:5,1440'],
        ], [], ['idle_timeout_minutes' => __('Sign out after this many minutes without activity')])->validate();

        $before = self::current()->toArray();
        $after = new self(
            twoFactorForAdmins: (bool) ($state['two_factor_for_admins'] ?? false),
            twoFactorForEveryone: (bool) ($state['two_factor_for_everyone'] ?? false),
            twoFactorRoles: array_map('intval', $state['two_factor_roles'] ?? []),
            idleTimeoutMinutes: (int) $state['idle_timeout_minutes'],
        );
        $after->save();

        $changes = array_filter($after->toArray(), fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);
        if ($changes) {
            app(SecurityLog::class)->record(SecurityLog::SECURITY_SETTINGS_CHANGED, $changes);
        }

        return $after;
    }

    public function save(): void
    {
        Setting::put(self::KEY, $this->toArray());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'two_factor_for_admins' => $this->twoFactorForAdmins,
            'two_factor_for_everyone' => $this->twoFactorForEveryone,
            'two_factor_roles' => $this->twoFactorRoles,
            'idle_timeout_minutes' => $this->idleTimeoutMinutes,
        ];
    }
}
