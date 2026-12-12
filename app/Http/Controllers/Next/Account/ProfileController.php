<?php

namespace App\Http\Controllers\Next\Account;

use App\Auth\TwoFactor;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Your profile (spec §4.9): name, email and password; two-factor has its own screen. */
final class ProfileController
{
    public function show(Request $request, TwoFactor $twoFactor): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Account/Profile', [
            'profile' => ['name' => $user->name, 'email' => $user->email],
            'twoFactor' => $twoFactor->enabled($user),
            'twoFactorUrl' => '/next/profile/two-factor',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);
        // Changing the email or the password needs the current password.
        $sensitive = filled($request->input('password')) || $email !== $user->email;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'confirmed', Password::default()],
            'current_password' => [$sensitive ? 'required' : 'nullable', 'current_password:web'],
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
            $request->session()->forget('password_hash_web');
        }

        Notice::success(__('Your profile is saved.'))->send();

        return back();
    }
}
