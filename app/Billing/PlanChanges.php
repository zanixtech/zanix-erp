<?php

namespace App\Billing;

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Permissions\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moving a customer to another plan (spec §8.1). When they have more active
 * users than the new plan allows, the change waits until their administrator
 * chooses who keeps access; the others are switched off, never deleted.
 */
class PlanChanges
{
    /** @return 'applied'|'pending' */
    public function change(Tenant $tenant, Plan $plan, string $cycle): string
    {
        $active = $tenant->run(fn () => DB::table('users')->where('is_active', true)->count());
        $tenant->forceFill(['billing_cycle' => in_array($cycle, ['monthly', 'yearly'], true) ? $cycle : 'monthly']);
        if ($plan->max_users !== null && $active > $plan->max_users) {
            $tenant->forceFill(['pending_plan_id' => $plan->id])->save();

            return 'pending';
        }
        $this->apply($tenant, $plan);

        return 'applied';
    }

    /**
     * The customer's choice for a waiting downgrade: these users keep access, the others are
     * switched off, and the new plan applies. Runs inside the customer's ERP.
     *
     * @param  list<int>  $keep
     */
    /** @return list<int> who keeps access unless the administrator chooses otherwise: administrators first, then the most recently active */
    public function suggestedKeep(Plan $plan): array
    {
        return User::query()->where('is_active', true)->orderByDesc('is_admin')->orderByDesc('updated_at')
            ->limit((int) ($plan->max_users ?? 0))->pluck('id')->all();
    }

    public function keepUsers(Tenant $tenant, array $keep, User $by): void
    {
        $plan = Plan::query()->findOrFail($tenant->pending_plan_id);
        $keep = array_values(array_unique(array_map('intval', $keep)));
        if ($plan->max_users !== null && count($keep) > $plan->max_users) {
            throw ValidationException::withMessages(['keep' => __('The :plan plan allows :max users; you chose :count.', ['plan' => $plan->name, 'max' => $plan->max_users, 'count' => count($keep)])]);
        }
        if (! User::query()->whereIn('id', $keep)->where(['is_active' => true, 'is_admin' => true])->exists()) {
            throw ValidationException::withMessages(['keep' => __('Keep at least one administrator, so someone can still manage Zanix.')]);
        }
        DB::transaction(function () use ($keep, $by) {
            foreach (User::query()->where('is_active', true)->whereNotIn('id', $keep)->get() as $user) {
                $user->forceFill(['is_active' => false])->save();
                app(SecurityLog::class)->record(SecurityLog::USER_ACTIVE_CHANGED, ['active' => false, 'reason' => 'plan_downgrade', 'by' => $by->name], $user);
            }
        });
        $this->apply($tenant, $plan);
    }

    private function apply(Tenant $tenant, Plan $plan): void
    {
        $tenant->forceFill(['plan_id' => $plan->id, 'pending_plan_id' => null, 'storage_limit_mb' => $plan->storage_mb])->save();
        app(PlanLimits::class)->forget();
    }
}
