<?php

namespace App\Owner;

use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The owner dashboard's figures (spec §8.2), shared by the React page and the
 * Filament widgets: headline numbers, new customers per month, trials ending.
 */
class OwnerDashboard
{
    /** Trials ending within this many days count as "this week" on the trial tile. */
    public const ENDING_SOON_DAYS = 7;

    /** The trials list shows those ending within this many days. */
    public const TRIALS_DAYS = 14;

    /** Months on the signups chart. */
    public const SIGNUP_MONTHS = 12;

    /**
     * Customer counts, plus money only for those who see it (spec §8.7: support doesn't see revenue).
     *
     * @return array{active: int, trial: int, endingSoon: int, readOnly: int, newThisMonth: int, money?: array{receivedThisMonth: float, receivedLastMonth: float, expectedPerMonth: float}}
     */
    public function stats(): array
    {
        $tenants = Tenant::query()->with('plan')->get();
        $count = fn (TenantStatus $status) => $tenants->where('status', $status)->count();
        $stats = [
            'active' => $count(TenantStatus::Active),
            'trial' => $count(TenantStatus::Trial),
            'endingSoon' => $tenants->where('status', TenantStatus::Trial)
                ->filter(fn (Tenant $t) => $t->trial_ends_at && $t->trial_ends_at->lte(now()->addDays(self::ENDING_SOON_DAYS)))->count(),
            'readOnly' => $count(TenantStatus::ReadOnly),
            'newThisMonth' => $tenants->filter(fn (Tenant $t) => $t->created_at?->isCurrentMonth())->count(),
        ];

        if (OwnerRole::current()?->seesMoney()) {
            $payments = app(Payments::class);
            // Expected from the plans of paying customers (a yearly plan counts as a twelfth).
            $stats['money'] = [
                'receivedThisMonth' => (float) $payments->receivedIn(now()),
                'receivedLastMonth' => (float) $payments->receivedIn(now()->subMonthNoOverflow()),
                'expectedPerMonth' => (float) $tenants->where('status', TenantStatus::Active)->sum(fn (Tenant $t) => $t->plan
                    ? ($t->billing_cycle === 'yearly' ? (float) $t->plan->yearly_price / 12 : (float) $t->plan->monthly_price) : 0),
            ];
        }

        return $stats;
    }

    /**
     * New customers per month, oldest first, ending with this month.
     *
     * @return list<array{month: Carbon, count: int}>
     */
    public function signups(): array
    {
        $months = collect(range(self::SIGNUP_MONTHS - 1, 0))->map(fn (int $i) => now()->startOfMonth()->subMonthsNoOverflow($i));
        $counts = Tenant::query()->where('created_at', '>=', $months->first())->get(['created_at'])
            ->countBy(fn (Tenant $t) => $t->created_at->format('Y-m'));

        return $months->map(fn (Carbon $m) => ['month' => $m, 'count' => (int) ($counts[$m->format('Y-m')] ?? 0)])->values()->all();
    }

    /** @return Builder<Tenant> trials ending in the next two weeks (or already past their end), soonest first */
    public function trialsEndingQuery(): Builder
    {
        return Tenant::query()->with('domains')->where('status', TenantStatus::Trial)
            ->where('trial_ends_at', '<=', now()->addDays(self::TRIALS_DAYS))->orderBy('trial_ends_at');
    }

    /** @return Collection<int, Tenant> */
    public function trialsEnding(): Collection
    {
        return $this->trialsEndingQuery()->get();
    }
}
