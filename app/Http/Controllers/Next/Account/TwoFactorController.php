<?php

namespace App\Http\Controllers\Next\Account;

use App\Auth\TwoFactor;
use App\Frontend\Area;
use App\Models\OwnerUser;
use App\Models\User;
use App\Notices\Notice;
use App\Security\TwoFactorPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Two-factor sign-in with an authenticator app (spec §4.9): set it up by
 * scanning a code and typing what the app shows; new recovery codes; turn
 * it off. People the company's policy requires are sent here until it's on.
 */
final class TwoFactorController
{
    /** The secret being set up, until the first code confirms it (encrypted in the session). */
    private const SETUP = 'zanix.two_factor.setup';

    /** Recovery codes, shown once after they are made; and where to go next. */
    private const SHOW_CODES = 'zanix.two_factor.codes';

    private const CONTINUE = 'zanix.two_factor.continue';

    public function show(Request $request, TwoFactor $twoFactor, TwoFactorPolicy $policy): Response
    {
        $area = Area::of($request);
        $user = $this->user($request);
        $enabled = $twoFactor->enabled($user);
        $secret = $enabled ? null : $this->setupSecret($request, $twoFactor);

        return Inertia::render('Account/TwoFactor', [
            'enabled' => $enabled,
            // All Zanix staff must use it (spec §4.9); in a company, its policy decides.
            'required' => $user instanceof OwnerUser || $policy->requiredFor($user),
            'recoveryCodesLeft' => $enabled ? $twoFactor->recoveryCodesLeft($user) : 0,
            'setup' => $secret ? ['secret' => $secret, 'qr' => $twoFactor->qrCode($user, $secret)] : null,
            'recoveryCodes' => $request->session()->get(self::SHOW_CODES),
            'continueUrl' => $request->session()->get(self::CONTINUE),
            'urls' => [
                'profile' => $area->url('profile'),
                'twoFactor' => $area->url('profile/two-factor'),
                'recoveryCodes' => $area->url('profile/two-factor/recovery-codes'),
            ],
        ]);
    }

    public function enable(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->user($request);
        abort_if($twoFactor->enabled($user), 409, __('Two-factor sign-in is already on.'));
        $secret = $this->setupSecret($request, $twoFactor);

        if (! $twoFactor->verify($user, (string) $request->input('code'), $secret)) {
            throw ValidationException::withMessages(['code' => __('That code didn\'t work. Check that the app shows Zanix ERP and type the 6-digit code it shows now.')]);
        }

        $codes = $twoFactor->enable($user, $secret);
        $request->session()->forget(self::SETUP);
        // Someone sent here to set it up goes on to where they were going.
        $continue = $request->session()->pull('url.intended');

        Notice::success(__('Two-factor sign-in is on.'))->send();

        return back()->with(self::SHOW_CODES, $codes)->with(self::CONTINUE, $continue ?? Area::of($request)->base());
    }

    public function recoveryCodes(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->enabledUser($request, $twoFactor);
        $this->confirm($request, $twoFactor, $user);

        Notice::success(__('New recovery codes are made. The old ones no longer work.'))->send();

        return back()->with(self::SHOW_CODES, $twoFactor->newRecoveryCodes($user));
    }

    public function disable(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->enabledUser($request, $twoFactor);
        $this->confirm($request, $twoFactor, $user, allowRecoveryCode: true);
        $twoFactor->disable($user);

        Notice::success(__('Two-factor sign-in is off.'))->send();

        return back();
    }

    /** A code from the app (or, to turn it off, a recovery code) proves the phone is still in hand. */
    private function confirm(Request $request, TwoFactor $twoFactor, User|OwnerUser $user, bool $allowRecoveryCode = false): void
    {
        $recovery = $allowRecoveryCode ? trim((string) $request->input('recovery_code')) : '';

        if ($recovery !== '') {
            if (! $twoFactor->useRecoveryCode($user, $recovery)) {
                throw ValidationException::withMessages(['recovery_code' => __('That recovery code didn\'t work. Each recovery code works once; check it and try again.')]);
            }

            return;
        }

        if (! $twoFactor->verify($user, (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => $allowRecoveryCode
                ? __('That code didn\'t work. Type the 6-digit code your authenticator app shows now, or use a recovery code.')
                : __('That code didn\'t work. Type the 6-digit code your authenticator app shows now.')]);
        }
    }

    private function setupSecret(Request $request, TwoFactor $twoFactor): string
    {
        $stored = $request->session()->get(self::SETUP);
        if (is_string($stored)) {
            return decrypt($stored);
        }

        $secret = $twoFactor->newSecret();
        $request->session()->put(self::SETUP, encrypt($secret));

        return $secret;
    }

    private function enabledUser(Request $request, TwoFactor $twoFactor): User|OwnerUser
    {
        $user = $this->user($request);
        abort_unless($twoFactor->enabled($user), 409, __('Two-factor sign-in is off. Set it up first.'));

        return $user;
    }

    private function user(Request $request): User|OwnerUser
    {
        /** @var User|OwnerUser */
        return $request->user(Area::of($request)->guard());
    }
}
