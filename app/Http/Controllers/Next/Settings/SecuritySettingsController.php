<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\ReactUrl;
use App\Models\Role;
use App\Notices\Notice;
use App\Security\SecuritySettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Company-wide security choices (spec §4.9): who must use 2FA, idle sign-out. Administrators only. */
final class SecuritySettingsController
{
    public function show(): Response
    {
        $s = SecuritySettings::current();

        return Inertia::render('Settings/Security', [
            'values' => [
                'two_factor_for_admins' => $s->twoFactorForAdmins,
                'two_factor_for_everyone' => $s->twoFactorForEveryone,
                'two_factor_roles' => array_map('strval', $s->twoFactorRoles),
                'idle_timeout_minutes' => (string) $s->idleTimeoutMinutes,
            ],
            'roles' => Role::query()->orderBy('name')->get()->map(fn (Role $r) => ['value' => (string) $r->id, 'label' => $r->name])->all(),
            'maxDevices' => SecuritySettings::MAX_DEVICES,
            'saveUrl' => ReactUrl::to('settings/security', absolute: false),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        SecuritySettings::change($request->all());
        Notice::success(__('Security settings saved.'))->send();

        return back();
    }
}
