<?php

namespace App\Frontend;

use App\Demo\Demo;
use App\Filament\App\Pages\ChooseUsersPage;
use App\Filament\App\Pages\SetupPage;
use App\Http\Controllers\UpdateController;
use App\Models\User;
use App\Setup\SampleData;
use App\Setup\SetupWizard;
use App\Tenancy\TenantBanner;
use App\Updates\Releases;

/**
 * What every ERP screen shows above its content, on both interfaces: the
 * shared demo (spec §9.1), the customer's plan status (spec §8.1–8.3), a
 * waiting downgrade, unfinished setup (spec §5.1), and the update prompt for
 * administrators (spec §4.8).
 */
final class ShellNotices
{
    public const CHOOSE_USERS = 'choose_users';

    public const SETUP = 'setup';

    /**
     * @param  list<string>  $except  banners for the page being shown, which says the same itself
     * @return list<array{key: string, text: string, link: array{label: string, url: string}|null}>
     */
    public static function banners(mixed $user, array $except = []): array
    {
        $banners = [];
        if (Demo::active()) {
            $banners[] = ['key' => 'demo', 'text' => __('This is the shared Zanix demo: everyone sees and can change the same company, and it is reset from time to time.'),
                'link' => ['label' => __('Start your own free trial'), 'url' => config('zanix.scheme').'://'.config('zanix.domain').'/signup']];
        }
        if ($note = TenantBanner::text()) {
            $banners[] = ['key' => 'plan', 'text' => $note, 'link' => null];
        }
        // Only ERP users (not the owner portal's staff) get the company's admin banners.
        $admin = $user instanceof User && $user->is_admin;
        if ($admin && ! in_array(self::CHOOSE_USERS, $except, true) && tenant()?->pending_plan_id) {
            $banners[] = ['key' => self::CHOOSE_USERS, 'text' => __('Your plan is changing and allows fewer users. Choose who keeps access.'),
                'link' => ['label' => __('Choose now'), 'url' => ChooseUsersPage::getUrl()]];
        }
        if ($admin && ! in_array(self::SETUP, $except, true) && (SetupWizard::pending() || SampleData::exists())) {
            $pending = SetupWizard::pending();
            $banners[] = ['key' => self::SETUP, 'text' => $pending ? __('Your company setup is not finished.') : __('This company still has the sample data from setup.'),
                'link' => ['label' => $pending ? __('Finish setup') : __('Delete it'), 'url' => SetupPage::getUrl()]];
        }

        return $banners;
    }

    /**
     * A published release waiting for this company, for an administrator who hasn't chosen "Later" for it.
     *
     * @return array{version: string, current: string, waiting: list<string>, required: ?string, notesHtml: string, updateUrl: string, laterUrl: string}|null
     */
    public static function update(mixed $user): ?array
    {
        $tenant = tenant();
        if (! $user instanceof User || ! $user->is_admin || ! $tenant) {
            return null;
        }
        $pending = app(Releases::class)->pendingFor($tenant);
        if (! $pending || session(UpdateController::LATER) === $pending['release']->version) {
            return null;
        }
        $deadline = $pending['deadline'];

        return [
            'version' => $pending['release']->version,
            'current' => $tenant->app_version ?: '—',
            'waiting' => $pending['waiting']->pluck('version')->all(),
            'required' => ! $pending['mandatory'] ? null : ($deadline
                ? __('This update is required. If you don\'t update before :date, it is applied automatically then.', ['date' => $deadline->timezone(config('app.timezone'))->format('Y-m-d H:i')])
                : __('This update is required.')),
            // Our own release notes, Markdown with HTML escaped (the same partial as the Filament prompt).
            'notesHtml' => view('zanix.release-notes', ['waiting' => $pending['waiting']])->render(),
            'updateUrl' => route('zanix.update', ['subdomain' => $tenant->subdomain()]),
            'laterUrl' => route('zanix.update.later', ['subdomain' => $tenant->subdomain()]),
        ];
    }
}
