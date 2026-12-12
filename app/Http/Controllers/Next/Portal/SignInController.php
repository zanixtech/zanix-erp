<?php

namespace App\Http\Controllers\Next\Portal;

use App\Auth\SignIn;
use App\Http\Middleware\ActivePortalUser;
use App\Models\PortalUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/** Signing in to and out of the customer portal (spec §6.3), with the same lockout as staff (spec §4.9). */
final class SignInController
{
    public function show(): Response|RedirectResponse
    {
        $person = Auth::guard('portal')->user();
        if ($person instanceof PortalUser && ActivePortalUser::allowed($person)) {
            return redirect()->to('/next/portal');
        }

        return Inertia::render('Portal/SignIn');
    }

    public function store(Request $request, SignIn $signIn): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ], [], ['email' => __('email'), 'password' => __('password')]);

        $signIn->attempt('portal', $data['email'], $data['password'], (bool) ($data['remember'] ?? false),
            fn ($person) => $person instanceof PortalUser && ActivePortalUser::allowed($person));
        $request->session()->regenerate();

        return redirect()->intended('/next/portal');
    }

    /** Signs out of the portal only: a member of staff signed in in the same browser stays signed in. */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('portal')->logout();
        $request->session()->regenerateToken();

        return redirect()->to('/next/portal/login');
    }
}
