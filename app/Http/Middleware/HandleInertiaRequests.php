<?php

namespace App\Http\Middleware;

use App\Frontend\Area;
use App\Frontend\Bell;
use App\Frontend\ShellNotices;
use App\Frontend\Sidebar;
use App\Frontend\UiStrings;
use App\Frontend\UserMenu;
use App\I18n\DatabaseTranslationLoader;
use App\LearningHub\LearningHub;
use App\Models\Language;
use App\Models\OwnerUser;
use App\Models\PortalUser;
use App\Models\User;
use App\Notices\NoticeDisplay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Middleware;
use Inertia\OnceProp;

/**
 * What every React screen gets from the server: who is signed in, which
 * company, the language and its direction, the sidebar and the interface
 * strings, all in the user's language (spec §4.3, §4.13).
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'inertia';

    /**
     * The interface's words (about half of a page's size) are sent once and kept by the browser until the language,
     * a translation or the release changes.
     *
     * @return array<string, OnceProp>
     */
    public function shareOnce(Request $request): array
    {
        $locale = app()->getLocale();

        return ['strings' => Inertia::once(fn () => UiStrings::all())
            ->as('strings:'.implode(':', [$locale, DatabaseTranslationLoader::version($locale), config('zanix.version')]))];
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $area = Area::of($request);
        $portal = $area === Area::Portal;
        $user = $area === Area::App ? Auth::guard('web')->user() : null;
        $owner = $area === Area::Owner ? Auth::guard('owner')->user() : null;
        $person = $portal ? Auth::guard('portal')->user() : null;

        return [
            ...parent::share($request),
            'app' => [
                'name' => 'Zanix ERP',
                'company' => tenancy()->initialized ? (string) tenant('name') : null,
                'version' => tenancy()->initialized ? tenant('app_version') : null,
                // The help button (spec §9.2): this screen's Learning Hub page.
                'helpUrl' => tenancy()->initialized && $area === Area::App ? app(LearningHub::class)->helpUrl($request->path()) : null,
            ],
            'locale' => [
                'code' => app()->getLocale(),
                'dir' => Language::isRtl() ? 'rtl' : 'ltr',
                'languages' => Language::enabled()->map(fn (Language $l) => ['code' => $l->code, 'name' => $l->native_name])->values()->all(),
            ],
            // Which part of Zanix this is, and where its home, profile and sign-out are.
            'area' => ['name' => $area->value, 'home' => $area->base(), 'profile' => $area->url('profile'), 'logout' => $area->url('logout')],
            'auth' => [
                'user' => match (true) {
                    $user instanceof User => ['name' => $user->name, 'email' => $user->email, 'isAdmin' => (bool) $user->is_admin, 'menu' => tenancy()->initialized ? UserMenu::items($user) : []],
                    // Zanix staff in the owner portal (spec §8.7).
                    $owner instanceof OwnerUser => ['name' => $owner->name, 'email' => $owner->email, 'isAdmin' => false, 'menu' => []],
                    default => null,
                },
                // Someone from a customer, on the customer portal (spec §6.3).
                'portalUser' => $person instanceof PortalUser ? ['name' => $person->name, 'email' => $person->email, 'customer' => $person->customerName()] : null,
            ],
            'sidebar' => fn () => match (true) {
                $user instanceof User => Sidebar::for($user, $request->url()),
                $owner instanceof OwnerUser => Sidebar::forOwner($request->url()),
                default => [],
            },
            // Banners above every screen, and the update prompt.
            'banners' => fn () => tenancy()->initialized && $user instanceof User ? ShellNotices::banners($user) : [],
            'update' => fn () => tenancy()->initialized && $user instanceof User ? ShellNotices::update($user) : null,
            // Notices sent while handling this or the previous request (App\Notices\Notice::send), shown once.
            // Notices kept for later (the bell): the ERP and the owner portal.
            'bell' => fn () => match (true) {
                $user instanceof User && tenancy()->initialized => Bell::for($user, Area::App),
                $owner instanceof OwnerUser => Bell::for($owner, Area::Owner),
                default => null,
            },
            'notices' => fn () => $request->hasSession() && ! $request->prefetch() ? $request->session()->pull(NoticeDisplay::SESSION_KEY, []) : [],
        ];
    }
}
