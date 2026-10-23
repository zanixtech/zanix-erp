<?php

namespace App\Security;

use App\Models\Setting;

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
