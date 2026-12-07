<?php

namespace App\Http\Controllers\Next\Settings;

use App\Billing\PlanChanges;
use App\Frontend\ReactUrl;
use App\Frontend\ShellNotices;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** A waiting downgrade (spec §8.1): the administrator chooses which users keep access; the others are switched off, not deleted. */
final class ChooseUsersController
{
    public function show(Request $request, PlanChanges $changes): Response
    {
        $plan = $this->plan();
        $users = User::query()->where('is_active', true)->orderBy('name')->get();

        return Inertia::render('Settings/ChooseUsers', [
            'intro' => __('Your Zanix plan is changing to :plan, which allows :max active users. You have :count. Tick the users who keep access; the others are switched off (not deleted: their history stays, and they can be switched on again if the plan allows).',
                ['plan' => $plan->name, 'max' => $plan->max_users, 'count' => $users->count()]),
            'max' => $plan->max_users,
            'users' => $users->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'admin' => (bool) $u->is_admin])->all(),
            'keep' => $changes->suggestedKeep($plan),
            // This page says the same as the banner, so the banner isn't shown on it.
            'banners' => ShellNotices::banners($request->user(), [ShellNotices::CHOOSE_USERS]),
            'saveUrl' => ReactUrl::to('settings/plan-users', absolute: false),
        ]);
    }

    public function save(Request $request, PlanChanges $changes): RedirectResponse
    {
        $keep = $request->validate(['keep' => ['array'], 'keep.*' => ['integer']])['keep'] ?? [];
        $plan = $this->plan()->name; // the pending plan, before it applies
        $changes->keepUsers(tenant(), $keep, $request->user());
        Notice::success(__('Done. The :plan plan now applies.', ['plan' => $plan]))->send();

        return redirect(ReactUrl::to('', absolute: false));
    }

    private function plan(): Plan
    {
        $tenant = tenant();
        abort_unless($tenant instanceof Tenant && $tenant->pending_plan_id, 403, __('Your plan isn\'t changing, so there is nothing to choose.'));

        return Plan::query()->findOrFail($tenant->pending_plan_id);
    }
}
