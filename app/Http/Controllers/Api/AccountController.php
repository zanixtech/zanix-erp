<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiTokens;
use App\Auth\SignIn;
use App\Auth\TwoFactor;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Security\TwoFactorPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Signing in from an app (spec §9.3: everything usable through the API), such
 * as the Zanix Field phone app: email and password, then the authenticator
 * code when the person has turned it on. Same lockout and security log as the
 * web sign-in; the app gets a personal API token that lasts 90 days.
 */
class AccountController
{
    public const DEVICE = 'Zanix Field';

    public function signIn(Request $request, SignIn $signIn, TwoFactor $twoFactor, TwoFactorPolicy $policy, ApiTokens $tokens): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:50'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ], [], ['email' => __('email'), 'password' => __('password')]);

        /** @var User $user */
        $user = $signIn->check('web', $data['email'], $data['password'], fn ($u) => $u instanceof User && $u->is_active);

        if (! $twoFactor->enabled($user) && $policy->requiredFor($user)) {
            // The web sends them to set it up first; an app can't, so it must not let them past it.
            throw ValidationException::withMessages(['email' => __('Your company requires an authenticator app for your account. Sign in on the web once to set it up, then sign in here with its code.')]);
        }
        if ($twoFactor->enabled($user)) {
            $field = filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code';
            if ($field === 'code' && blank($data['code'] ?? null)) {
                throw ValidationException::withMessages(['code' => __('This account uses an authenticator app. Send the 6-digit code it shows now as "code", or a recovery code as "recovery_code".')]);
            }

            $ok = $field === 'recovery_code'
                ? $twoFactor->useRecoveryCode($user, (string) $data['recovery_code'])
                : $twoFactor->verify($user, (string) $data['code']);
            if (! $ok) {
                // Wrong codes count towards the same lockout as wrong passwords.
                $signIn->recordFailure('web', $user->email);

                throw ValidationException::withMessages([$field => $field === 'code'
                    ? __('That code didn\'t work. Type the 6-digit code your authenticator app shows now, or use a recovery code.')
                    : __('That recovery code didn\'t work. Each recovery code works once; check it and try again.')]);
            }
        }

        $signIn->succeeded($user->email);
        $name = Str::limit(trim((string) ($data['device_name'] ?? '')) ?: self::DEVICE, 100, '');
        $token = $tokens->create($user, $name, '90');

        return response()->json([
            'token' => $token,
            'expires_at' => now()->addDays(90)->toIso8601String(),
            'me' => $this->profile($user),
        ], 201);
    }

    /** Signs this app out: its token stops working. Other tokens stay. */
    public function signOut(Request $request, ApiTokens $tokens): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 404);

        return response()->json(['message' => $tokens->revoke($user, $token)->title]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->profile($user)]);
    }

    /**
     * Who is signed in and what they may use: the app shows only these
     * companies, branches, warehouses and cash boxes, and only the buttons
     * their permissions allow.
     *
     * @return array<string, mixed>
     */
    private function profile(User $user): array
    {
        $permissions = app(Permissions::class);
        $links = app(LinkOptions::class);
        $company = $user->currentCompany();

        $restrictions = [];
        foreach (Permissions::RESTRICTABLE as $name) {
            $docType = DocType::query()->where('name', $name)->first();
            $ids = $docType ? $permissions->allowedIds($user, $docType) : null;
            // null: every record of this kind.
            $restrictions[$name] = $ids === null ? null
                : array_map(fn (int $id) => ['id' => $id, 'name' => $links->label($name, $id)], $ids);
        }

        $can = [];
        foreach (DocType::query()->where('is_child', false)->orderBy('id')->get() as $docType) {
            $allowed = array_values(array_map(fn (PermissionType $p) => $p->value,
                array_filter(PermissionType::cases(), fn (PermissionType $p) => $permissions->can($user, $docType, $p))));
            if (in_array(PermissionType::Read->value, $allowed, true)) {
                $can[$docType->name] = $allowed;
            }
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'locale' => $user->locale,
            'is_admin' => (bool) $user->is_admin,
            'two_factor' => app(TwoFactor::class)->enabled($user),
            'roles' => $user->roles()->orderBy('name')->get(['roles.id', 'roles.name'])->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->all(),
            'company' => $company ? ['id' => $company->id, 'name' => $links->label('company', $company->id),
                // Customer visits in the field app: how close a check-in must be, and whether selling waits for one.
                'visit_distance' => (int) ($company->visit_distance ?? 50), 'visit_required' => (bool) $company->visit_required] : null,
            'restrictions' => $restrictions,
            'permissions' => $can,
        ];
    }
}
