<?php

namespace App\Http\Middleware;

use App\Frontend\ShellNotices;
use App\Frontend\Sidebar;
use App\Frontend\UiStrings;
use App\Frontend\UserMenu;
use App\LearningHub\LearningHub;
use App\Models\Language;
use App\Models\PortalUser;
use App\Models\User;
use App\Notices\NoticeDisplay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;

/**
 * What every React screen gets from the server: who is signed in, which
 * company, the language and its direction, the sidebar and the interface
 * strings, all in the user's language (spec §4.3, §4.13).
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'inertia';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $portal = SetLocale::isPortal($request);
        $user = $portal ? null : $request->user();
        $person = $portal ? Auth::guard('portal')->user() : null;

        return [
            ...parent::share($request),
            'app' => [
                'name' => 'Zanix ERP',
                'company' => tenancy()->initialized ? (string) tenant('name') : null,
                'version' => tenancy()->initialized ? tenant('app_version') : null,
                // The help button (spec §9.2): this screen's Learning Hub page.
                'helpUrl' => tenancy()->initialized && ! $portal ? app(LearningHub::class)->helpUrl($request->path()) : null,
            ],
            'locale' => [
                'code' => app()->getLocale(),
                'dir' => Language::isRtl() ? 'rtl' : 'ltr',
                'languages' => Language::enabled()->map(fn (Language $l) => ['code' => $l->code, 'name' => $l->native_name])->values()->all(),
            ],
            'auth' => [
                'user' => $user instanceof User ? ['name' => $user->name, 'email' => $user->email, 'isAdmin' => (bool) $user->is_admin, 'menu' => tenancy()->initialized ? UserMenu::items($user) : []] : null,
                // Someone from a customer, on the customer portal (spec §6.3).
                'portalUser' => $person instanceof PortalUser ? ['name' => $person->name, 'email' => $person->email, 'customer' => $person->customerName()] : null,
            ],
            'sidebar' => fn () => $user instanceof User ? Sidebar::for($user, $request->url()) : [],
            'strings' => fn () => UiStrings::all(),
            // Banners above every screen and the update prompt, as on the Filament pages.
            'banners' => fn () => tenancy()->initialized && $user instanceof User ? ShellNotices::banners($user) : [],
            'update' => fn () => tenancy()->initialized && $user instanceof User ? ShellNotices::update($user) : null,
            // Notices sent while handling this or the previous request (App\Notices\Notice::send), shown once.
            'notices' => fn () => $request->hasSession() ? $request->session()->pull(NoticeDisplay::SESSION_KEY, []) : [],
        ];
    }
}
