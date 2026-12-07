<?php

namespace App\Http\Controllers;

use App\Models\DocType;
use App\Models\Document;
use App\Models\PortalUser;
use App\Portal\PortalInvites;
use App\Printing\PrintRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** The customer portal's own small pages (spec §6.3): choosing a password from an invite, and an invoice's PDF. */
class PortalController
{
    public function invite(string $subdomain, string $token, PortalInvites $invites): View
    {
        $user = $invites->userForToken($token);

        return view('portal.invite', ['user' => $user, 'token' => $token]);
    }

    public function acceptInvite(Request $request, string $subdomain, string $token, PortalInvites $invites): RedirectResponse
    {
        $user = $invites->userForToken($token);
        abort_unless($user, 404);
        $request->validate(['password' => ['required', 'confirmed', Password::min(10)]], [], ['password' => __('password')]);

        $user->forceFill(['password' => $request->input('password'), 'invite_token' => null, 'invite_expires_at' => null])->save();
        Auth::guard('portal')->login($user);
        $request->session()->regenerate();

        return redirect()->to('/next/portal');
    }

    public function invoice(string $subdomain, int $id, PrintRenderer $renderer): Response
    {
        /** @var PortalUser $user */
        $user = Auth::guard('portal')->user();
        $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()
            ->where(['customer_id' => $user->customer_id, 'docstatus' => 1])->find($id);
        abort_unless($invoice, 404);

        return response($renderer->pdf($invoice, null, app()->getLocale()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.Str::slug($invoice->name).'.pdf"',
        ]);
    }
}
