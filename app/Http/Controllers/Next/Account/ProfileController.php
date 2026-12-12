<?php

namespace App\Http\Controllers\Next\Account;

use App\Auth\TwoFactor;
use App\Frontend\Area;
use App\Models\OwnerUser;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Your profile (spec §4.9), in the ERP and the owner portal: name, email and password; two-factor has its own screen. */
final class ProfileController
{
    public function show(Request $request, TwoFactor $twoFactor): Response
    {
        $area = Area::of($request);
        $user = $this->user($request);

        return Inertia::render('Account/Profile', [
            'profile' => ['name' => $user->name, 'email' => $user->email],
            'twoFactor' => $twoFactor->enabled($user),
            'saveUrl' => $area->url('profile'),
            'twoFactorUrl' => $area->url('profile/two-factor'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $guard = Area::of($request)->guard();
        $user = $this->user($request);
        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);
        // Changing the email or the password needs the current password.
        $sensitive = filled($request->input('password')) || $email !== $user->email;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique($user::class, 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'confirmed', Password::default()],
            'current_password' => [$sensitive ? 'required' : 'nullable', 'current_password:'.$guard],
        ], [
            'current_password.current_password' => __('That is not your current password.'),
        ], ['name' => __('name'), 'email' => __('email'), 'password' => __('new password'), 'current_password' => __('current password')]);

        $user->fill(['name' => $data['name'], 'email' => $data['email']]);
        if (filled($data['password'] ?? null)) {
            $user->password = $data['password'];
        }
        $user->save();

        if (filled($data['password'] ?? null)) {
            // Keep this device signed in: the session's password check starts again from the new password.
            $request->session()->forget('password_hash_'.$guard);
        }

        Notice::success(__('Your profile is saved.'))->send();

        return back();
    }

    private function user(Request $request): User|OwnerUser
    {
        /** @var User|OwnerUser */
        return $request->user(Area::of($request)->guard());
    }
}
