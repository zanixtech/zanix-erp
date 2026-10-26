<?php

namespace App\Billing;

use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The current customer's plan limits (spec §8.1), checked inside their ERP:
 * modules outside the plan are hidden everywhere (through permissions), and
 * users and companies beyond the limit are refused. A customer without a plan
 * (e.g. Zanix's own or the demo) has no limits.
 */
class PlanLimits
{
    /** @var array<string, ?Plan> per tenant, for the request */
    private array $plans = [];

    public function plan(): ?Plan
    {
        $tenant = tenant();
        if (! $tenant instanceof Tenant || ! $tenant->plan_id) {
            return null;
        }

        return $this->plans[$tenant->id] ??= Plan::query()->find($tenant->plan_id);
    }

    public function allowsModule(?string $module): bool
    {
        return ! $module || ! ($plan = $this->plan()) || $plan->includes($module);
    }

    /** Before a user is added or switched back on. */
    public function checkUsers(int $adding = 1): void
    {
        $max = $this->plan()?->max_users;
        $active = DB::table('users')->where('is_active', true)->count();
        if ($max !== null && $active + $adding > $max) {
            throw ValidationException::withMessages(['email' => __('Your plan allows :max active users and you have :count. Switch off a user you no longer need, or ask Zanix for a bigger plan.', ['max' => $max, 'count' => $active])]);
        }
    }

    /** Before a company is added. */
    public function checkCompanies(): void
    {
        $max = $this->plan()?->max_companies;
        $count = DB::table('companies')->count();
        if ($max !== null && $count >= $max) {
            throw ValidationException::withMessages(['name' => __('Your plan allows :max companies and you have :count. Ask Zanix for a bigger plan to add another.', ['max' => $max, 'count' => $count])]);
        }
    }

    public function forget(): void
    {
        $this->plans = [];
    }
}
