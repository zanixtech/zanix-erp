<?php

namespace App\Navigation;

use App\Crm\Pipeline;
use App\Enums\OwnerRole;
use App\Frontend\ReactUrl;
use App\Models\DocType;
use App\Models\OwnerUser;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Pos\HeldSales;
use App\Pos\PosScreen;
use App\Reports\Report;
use App\Reports\ReportRegistry;
use Closure;
use Illuminate\Support\Str;

/**
 * Every screen the sidebar can show (spec §4.13, §8): the ERP's and the owner
 * portal's, each with who may open it, plus one list per document type and
 * one entry per report, from the metadata. The sidebar, the Desktop and the
 * home page's links all read it, so a screen is declared once.
 *
 * Inside a module, screens come by their sort, lowest first; screens with the
 * same sort keep the order they are declared in here.
 */
final class Screens
{
    /** @return list<Screen> the ERP screens this user may open, sorted, in no particular module order */
    public static function app(User $user): array
    {
        $screens = [];
        foreach (self::appPages() as $key => $page) {
            if ($key === 'doctypes') {
                array_push($screens, ...self::docTypes($user));
            } elseif ($key === 'reports') {
                array_push($screens, ...self::reports($user));
            } elseif (($page['visible'])($user)) {
                $screens[] = self::make($key, $page);
            }
        }

        return self::sorted($screens);
    }

    /** One ERP page, when this user may open it, e.g. "crm_pipeline"; not doc types or reports. */
    public static function appPage(string $key, User $user): ?Screen
    {
        $page = self::appPages()[$key] ?? null;

        return is_array($page) && ($page['visible'])($user) ? self::make($key, $page) : null;
    }

    /**
     * The ERP screens this user may open, by module: those in no module ("") first,
     * then the modules in the user's order (SidebarLayout), then any other module
     * a doc type names, in the order its first screen comes.
     *
     * @return array<string, list<Screen>> module key ("" for none) => its screens, sorted
     */
    public static function byModule(User $user): array
    {
        $position = array_flip(SidebarLayout::order($user));

        return collect(self::app($user))
            ->groupBy(fn (Screen $screen) => (string) $screen->module)
            ->sortBy(fn ($screens, string $module) => $module === '' ? -1 : ($position[$module] ?? count($position)))
            ->map(fn ($screens, string $module) => $screens->sortBy(fn (Screen $screen) => SidebarLayout::groupSort($module, $screen->group))->values()->all())
            ->all();
    }

    /** @return list<Screen> the owner portal's screens this member of Zanix staff may open (their role decides), sorted */
    public static function owner(?OwnerUser $user): array
    {
        $role = $user?->role;
        $screens = [];
        foreach (self::ownerPages() as $key => $page) {
            if (($page['visible'])($role)) {
                $screens[] = self::make($key, $page);
            }
        }

        return self::sorted($screens);
    }

    /**
     * ERP pages, in declaration order; "doctypes" and "reports" mark where the
     * document lists and the reports go.
     *
     * @return array<string, array{module: ?string, label: Closure(): string, icon: ?string, url: Closure(): string, sort: int, visible: Closure(User): bool}|null>
     */
    private static function appPages(): array
    {
        $admin = fn (User $user) => (bool) $user->is_admin;
        $can = fn (string $doctype, PermissionType $permission) => fn (User $user) => app(Permissions::class)->can($user, DocType::named($doctype), $permission);

        return [
            'dashboard' => self::page(null, fn () => __('Home'), 'heroicon-o-home', '', -2, fn () => true),
            'desktop' => self::page(null, fn () => __('All apps'), 'heroicon-o-squares-2x2', 'desktop', -1, fn () => true), // right after Home
            'pos' => self::page('pos', fn () => __('Point of Sale'), null, 'pos', SidebarLayout::itemSort('pos'), fn (User $user) => PosScreen::canUse($user)),
            'pos_holds' => self::page('pos', fn () => __('Offline Sales to Review'), null, 'pos-held-sales', SidebarLayout::itemSort('pos_holds'),
                fn (User $user) => HeldSales::canReview($user)),
            'customer_portal' => self::page('selling', fn () => __('Customer Portal'), null, 'portal-users', SidebarLayout::itemSort('customer_portal'),
                $can('customer', PermissionType::Write)),
            'chart_of_accounts' => self::page('accounting', fn () => __('Chart of Accounts'), null, 'accounting/chart-of-accounts',
                SidebarLayout::itemSort('chart_of_accounts'), $can('account', PermissionType::Read)),
            'crm_pipeline' => self::page('crm', fn () => __('Pipeline'), null, 'crm/pipeline', SidebarLayout::itemSort('crm_pipeline'),
                fn (User $user) => Pipeline::canOpen($user)),
            'doctypes' => null,
            'reports' => null,
            'data_export' => self::page('settings', fn () => __('Export all data'), null, 'settings/export', -1, $admin),
            'email_settings' => self::page('settings', fn () => __('Email'), null, 'settings/email', -1, $admin),
            'storage' => self::page('settings', fn () => __('Storage'), null, 'settings/storage', -1, $admin),
            'form_labels' => self::page('settings', fn () => __('Form labels'), null, 'settings/form-labels', -1, $admin),
            'naming_series' => self::page('settings', fn () => Str::ucwords(__('Naming series')), null, 'settings/naming-series', -1, $admin),
            'print_formats' => self::page('settings', fn () => Str::ucwords(__('Print formats')), null, 'settings/print-formats', -1, $admin),
            'webhooks' => self::page('settings', fn () => Str::ucwords(__('Webhooks')), null, 'settings/webhooks', -1, $admin),
            'users' => self::page('users', fn () => Str::ucwords(__('Users')), null, 'settings/users', 1, $admin),
            'roles' => self::page('users', fn () => Str::ucwords(__('Roles')), null, 'settings/roles', 2, $admin),
            'security_log' => self::page('users', fn () => Str::ucwords(__('Security log')), null, 'settings/security-log', 3, $admin),
            'security_settings' => self::page('users', fn () => __('Security settings'), null, 'settings/security', 4, $admin),
        ];
    }

    /** @return array<string, array{module: ?string, label: Closure(): string, icon: ?string, url: Closure(): string, sort: int, visible: Closure(?OwnerRole): bool}> */
    private static function ownerPages(): array
    {
        $path = fn (string $path = '') => rtrim(config('zanix.owner_path').'/'.$path, '/');
        $managesCustomers = fn (?OwnerRole $role) => (bool) $role?->managesCustomers(); // owner and support
        $seesMoney = fn (?OwnerRole $role) => (bool) $role?->seesMoney();
        $isOwner = fn (?OwnerRole $role) => (bool) $role?->isOwner();
        $ownerOrSupport = fn (?OwnerRole $role) => in_array($role, [OwnerRole::Owner, OwnerRole::Support], true);

        return [
            'home' => self::page(null, fn () => __('Dashboard'), 'heroicon-o-home', $path(), -2, fn () => true),
            'demo' => self::page(null, fn () => __('Demo'), 'heroicon-o-play', $path('demo'), -1, $managesCustomers),
            'learning_hub' => self::page(null, fn () => __('Learning Hub'), 'heroicon-o-academic-cap', $path('learning-hub'), -1, $managesCustomers),
            'number_words' => self::page(null, fn () => __('Number words'), 'heroicon-o-hashtag', $path('number-words'), -1, $ownerOrSupport),
            'translations' => self::page(null, fn () => __('Translations'), 'heroicon-o-language', $path('translations'), -1, $ownerOrSupport),
            'customers' => self::page(null, fn () => Str::ucwords(__('Customers')), 'heroicon-o-building-office-2', $path('customers'), 1, fn () => true),
            'payments' => self::page(null, fn () => Str::ucwords(__('Payments')), 'heroicon-o-banknotes', $path('payments'), 2, $seesMoney),
            'plans' => self::page(null, fn () => Str::ucwords(__('Plans')), 'heroicon-o-rectangle-stack', $path('plans'), 2, $seesMoney),
            'backups' => self::page(null, fn () => Str::ucwords(__('Backups')), 'heroicon-o-archive-box', $path('backups'), 3, $isOwner),
            'releases' => self::page(null, fn () => Str::ucwords(__('Releases')), 'heroicon-o-rocket-launch', $path('releases'), 4, $isOwner),
            'staff' => self::page(null, fn () => Str::ucwords(__('Staff')), 'heroicon-o-user-group', $path('staff'), 9, $isOwner),
        ];
    }

    /** @return list<Screen> one list per document type the user may read (the chart of accounts has its own screen) */
    private static function docTypes(User $user): array
    {
        if (! tenancy()->initialized) {
            return [];
        }
        $permissions = app(Permissions::class);

        return DocType::query()->where('is_child', false)->where('name', '!=', 'account')->orderBy('module')->orderBy('id')->get()
            ->filter(fn (DocType $docType) => $permissions->can($user, $docType, PermissionType::Read))
            ->map(fn (DocType $docType) => new Screen('doctype:'.$docType->name, SidebarLayout::moduleOf($docType), $docType->displayLabel(), null,
                ReactUrl::to('d/'.$docType->name), SidebarLayout::itemSort($docType->name), SidebarLayout::groupOf((string) $docType->module, $docType->name)))
            ->values()->all();
    }

    /** @return list<Screen> one entry per report the user may open */
    private static function reports(User $user): array
    {
        if (! tenancy()->initialized) {
            return [];
        }

        return collect(ReportRegistry::all())
            ->filter(fn (Report $report) => ReportRegistry::canOpen($user, $report))
            ->map(fn (Report $report, string $key) => new Screen('report:'.$key, $report->module(), $report->label(), null, ReactUrl::to('reports/'.$key),
                $report->module() === 'reports' ? -1 : SidebarLayout::itemSort('report:'.$key), SidebarLayout::groupOf($report->module(), 'report:'.$key)))
            ->values()->all();
    }

    /** @return array{module: ?string, label: Closure(): string, icon: ?string, url: Closure(): string, sort: int, visible: Closure} */
    private static function page(?string $module, Closure $label, ?string $icon, string $path, int $sort, Closure $visible): array
    {
        return ['module' => $module, 'label' => $label, 'icon' => $icon, 'url' => fn () => ReactUrl::to($path), 'sort' => $sort, 'visible' => $visible];
    }

    private static function make(string $key, array $page): Screen
    {
        $module = $page['module'];

        return new Screen($key, $module === null ? null : SidebarLayout::shownIn($module), ($page['label'])(), $page['icon'], ($page['url'])(), $page['sort'],
            $module === null ? null : SidebarLayout::groupOf($module, $key));
    }

    /**
     * @param  list<Screen>  $screens
     * @return list<Screen> by sort; the same sort keeps the declared order
     */
    private static function sorted(array $screens): array
    {
        return collect($screens)->sortBy(fn (Screen $screen) => $screen->sort)->values()->all();
    }
}
