<?php

namespace App\Portal;

use App\Mail\NoticeMail;
use App\Messaging\EmailNotConfigured;
use App\Messaging\TenantMailer;
use App\Models\PortalUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inviting a customer's people to the portal (spec §6.3): a one-time link to
 * set their password, emailed when the company's email is set up, otherwise
 * shown to staff to pass on (spec §4.7: no silent fallback).
 */
class PortalInvites
{
    /** @return array{user: PortalUser, link: string, emailed: bool} */
    public function invite(int $customerId, string $name, string $email, string $subdomain): array
    {
        $email = mb_strtolower(trim($email));
        $user = PortalUser::query()->where('email', $email)->first();
        if ($user && $user->customer_id !== $customerId) {
            throw ValidationException::withMessages(['email' => __(':email already uses the portal for another customer. Use another address.', ['email' => $email])]);
        }
        $user ??= new PortalUser(['customer_id' => $customerId, 'email' => $email]);
        $user->fill(['name' => trim($name), 'is_active' => true])->save();

        $link = route('zanix.portal.invite', ['subdomain' => $subdomain, 'token' => $user->newInvite()]);
        $company = DB::table('companies')->orderBy('id')->value('name');
        try {
            app(TenantMailer::class)->send((new NoticeMail(
                __('Your access to :company\'s customer portal', ['company' => $company]),
                __("Hello :name,\n\nYou can now see your invoices from :company online. Open this link within 7 days to choose your password:\n\n:link\n\nThank you.", ['name' => $user->name, 'company' => $company, 'link' => $link]),
            ))->to($user->email));
            $emailed = true;
        } catch (EmailNotConfigured) {
            $emailed = false;
        }

        return ['user' => $user, 'link' => $link, 'emailed' => $emailed];
    }

    public function userForToken(string $token): ?PortalUser
    {
        return PortalUser::query()->where('invite_token', hash('sha256', $token))->where('invite_expires_at', '>', now())->where('is_active', true)->first();
    }
}
