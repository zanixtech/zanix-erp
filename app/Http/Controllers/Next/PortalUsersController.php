<?php

namespace App\Http\Controllers\Next;

use App\Frontend\Paged;
use App\Frontend\ReactUrl;
use App\Models\DocType;
use App\Models\PortalUser;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Portal\PortalInvites;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Who from which customer can use the customer portal (spec §6.3). People are invited from the customer's page. */
final class PortalUsersController
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $this->authorize($request);
        $search = trim($request->string('search')->toString());
        $page = PortalUser::query()
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $q->where(fn ($q) => $q->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]));
            })
            ->orderBy('name')->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('PortalUsers', [
            'search' => $search,
            'intro' => __('Customers\' people sign in at :url to see their invoices. Invite them from the customer\'s page (Invite to portal).', ['url' => url('/portal')]),
            'users' => Paged::of($page, fn (PortalUser $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'customer' => $u->customerName(),
                'active' => (bool) $u->is_active,
                'password' => $u->password ? __('Set') : __('Invited'),
                'lastSignIn' => $u->last_login_at?->diffForHumans(),
                'resendUrl' => ReactUrl::to("portal-users/{$u->id}/resend", absolute: false),
                'toggleUrl' => ReactUrl::to("portal-users/{$u->id}/toggle", absolute: false),
            ]),
        ]);
    }

    public function resend(Request $request, PortalInvites $invites, string $subdomain, int $id): RedirectResponse
    {
        $this->authorize($request);
        $invites->resend(PortalUser::query()->findOrFail($id), $subdomain)->send();

        return back();
    }

    public function toggle(Request $request, PortalInvites $invites, string $subdomain, int $id): RedirectResponse
    {
        $this->authorize($request);
        $invites->toggle(PortalUser::query()->findOrFail($id))->send();

        return back();
    }

    /** The same people who may change customers. */
    private function authorize(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();
        try {
            app(Permissions::class)->authorize($user, DocType::named('customer'), PermissionType::Write);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }
    }
}
