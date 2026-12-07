<?php

namespace App\Http\Controllers\Next\Account;

use App\Frontend\ReactUrl;
use App\Models\User;
use App\Notices\Notice;
use App\Selling\Approvals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** A manager's approval PIN (spec §6.3): typed on a cashier's screen to approve a bigger discount, credit or refund. */
final class ApprovalPinController
{
    public function show(Request $request, Approvals $approvals): Response
    {
        $this->authorize($request, $approvals);

        return Inertia::render('Account/ApprovalPin', ['saveUrl' => ReactUrl::to('approval-pin', absolute: false)]);
    }

    public function save(Request $request, Approvals $approvals): RedirectResponse
    {
        $approvals->setPin($this->authorize($request, $approvals), $request->only(['password', 'pin', 'pin_confirmation']));
        Notice::success(__('Your approval PIN is saved.'))->send();

        return back();
    }

    private function authorize(Request $request, Approvals $approvals): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($approvals->canApprove($user), 403, __('Only managers who approve discounts, credit limits and refunds have an approval PIN.'));

        return $user;
    }
}
