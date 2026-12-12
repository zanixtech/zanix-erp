<?php

namespace App\Updates;

use App\Http\Controllers\UpdateController;
use App\Models\Tenant;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Support\Carbon;

/** "Zanix version" (spec §4.8): which version a company runs, and the updates waiting for it. Anyone may look; administrators update. */
final class VersionScreen
{
    public function __construct(private readonly Releases $releases) {}

    /** @return array<string, mixed> */
    public function data(Tenant $tenant, User $user): array
    {
        $pending = $this->releases->pendingFor($tenant);
        $deadline = $pending['deadline'] ?? null;

        return [
            'version' => (string) ($tenant->app_version ?: '—'),
            'since' => $tenant->app_version_at ? Carbon::parse($tenant->app_version_at)->toDateString() : null,
            'pending' => $pending ? [
                'count' => $pending['waiting']->count(),
                'badge' => trans_choice(':count update waiting|:count updates waiting', $pending['waiting']->count()),
                'required' => ! $pending['mandatory'] ? null : ($deadline
                    ? __('This update is required. If you don\'t update before :date, it is applied automatically then.', ['date' => $deadline->timezone(config('app.timezone'))->format('Y-m-d H:i')])
                    : __('This update is required.')),
                'what' => ($pending['waiting']->count() > 1
                    ? __('Updating installs all of them at once and moves you to Zanix :version.', ['version' => $pending['release']->version])
                    : __('Updating moves you to Zanix :version.', ['version' => $pending['release']->version]))
                    .' '.__('A full backup is taken first; everyone in your company sees a short "being updated" page for a minute or two.'),
                'notesHtml' => view('zanix.release-notes', ['waiting' => $pending['waiting']])->render(),
                'running' => (bool) $tenant->updating_since,
                'updateUrl' => $user->is_admin ? route('zanix.update', ['subdomain' => $tenant->subdomain()]) : null,
            ] : null,
        ];
    }

    /** "Check for updates": also undoes "Later", so the update prompt shows again. */
    public function check(Tenant $tenant): Notice
    {
        session()->forget(UpdateController::LATER);
        $pending = $this->releases->pendingFor($tenant);

        return $pending
            ? Notice::info(trans_choice(':count update is waiting: Zanix :version.|:count updates are waiting, up to Zanix :version.', $pending['waiting']->count(), ['version' => $pending['release']->version]))
            : Notice::success(__('Zanix is up to date (:version).', ['version' => (string) ($tenant->app_version ?: '—')]));
    }
}
