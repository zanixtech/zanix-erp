<?php

namespace App\Http\Controllers\Next;

use App\Frontend\ReactUrl;
use App\Models\User;
use App\Notices\Notice;
use App\Pos\PosScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The POS screen (spec §6.4). Without an open shift it opens one; with one,
 * the till runs in the browser (resources/js/inertia/lib/pos): scans are
 * looked up locally, carts can be held, sales can be made offline, and the
 * till's own calls (pos-api) price, pay, check a price or refund.
 */
final class PosController
{
    public function show(Request $request, string $subdomain): Response
    {
        $user = $this->user($request);
        $shift = PosScreen::shift($user);
        $profiles = $shift ? [] : PosScreen::profiles($user);

        return Inertia::render('Pos', [
            'till' => $shift ? PosScreen::config($shift, $subdomain) : null,
            'profiles' => collect($profiles)->map(fn (string $name, int $id) => ['value' => (string) $id, 'label' => $name])->values()->all(),
            'newProfileUrl' => $shift || $profiles ? null : ReactUrl::to('d/pos_profile/new', absolute: false),
            'openUrl' => ReactUrl::to('pos', absolute: false),
        ]);
    }

    public function open(Request $request, string $subdomain): RedirectResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'pos_profile_id' => ['required', 'integer'],
            'opening_cash' => ['nullable', 'numeric', 'min:0'],
        ], [], ['pos_profile_id' => __('Till'), 'opening_cash' => __('Cash in the drawer now')]);
        abort_unless(array_key_exists((int) $data['pos_profile_id'], PosScreen::profiles($user)), 403, __('You can\'t use this till. Ask an administrator to give you access to it.'));

        try {
            PosScreen::openShift($user, (int) $data['pos_profile_id'], isset($data['opening_cash']) ? (string) $data['opening_cash'] : null);
        } catch (ValidationException $e) {
            Notice::danger(__('The shift is not open yet.'))->body(collect($e->errors())->flatten()->first())->persistent()->send();

            return back();
        }

        return redirect(ReactUrl::to('pos', absolute: false));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless(PosScreen::canUse($user), 403, __('You can\'t sell at the till. Ask an administrator for permission to create sales invoices and POS shifts.'));

        return $user;
    }
}
