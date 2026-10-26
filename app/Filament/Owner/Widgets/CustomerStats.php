<?php

namespace App\Filament\Owner\Widgets;

use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** The owner dashboard's headline numbers (spec §8.2): active customers, trials and those ending, read-only, new this month, monthly revenue. */
class CustomerStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $tenants = Tenant::query()->with('plan')->get();
        $count = fn (TenantStatus $status) => $tenants->where('status', $status)->count();
        $endingSoon = $tenants->where('status', TenantStatus::Trial)->filter(fn (Tenant $t) => $t->trial_ends_at && $t->trial_ends_at->lte(now()->addDays(7)))->count();
        // Monthly revenue from the plans of paying customers (a yearly plan counts as a twelfth); payments come with the payments step.
        $monthly = $tenants->where('status', TenantStatus::Active)->sum(fn (Tenant $t) => $t->plan
            ? ($t->billing_cycle === 'yearly' ? (float) $t->plan->yearly_price / 12 : (float) $t->plan->monthly_price) : 0);

        return [
            Stat::make(__('Active customers'), (string) $count(TenantStatus::Active)),
            Stat::make(__('On trial'), (string) $count(TenantStatus::Trial))->description(trans_choice('{0} none end this week|{1} 1 ends this week|[2,*] :count end this week', $endingSoon, ['count' => $endingSoon])),
            Stat::make(__('Read-only'), (string) $count(TenantStatus::ReadOnly))->description(__('Trial over or not renewed')),
            Stat::make(__('New this month'), (string) $tenants->filter(fn (Tenant $t) => $t->created_at?->isCurrentMonth())->count()),
            // Money is for the owner and finance only (spec §8.7: support doesn't see revenue).
            ...(OwnerRole::current()?->seesMoney() ? [
                Stat::make(__('Received this month'), '$'.number_format((float) app(Payments::class)->receivedIn(now()), 2))
                    ->description(__('Last month: $:amount', ['amount' => number_format((float) app(Payments::class)->receivedIn(now()->subMonthNoOverflow()), 2)])),
                Stat::make(__('Expected per month'), '$'.number_format($monthly, 2))->description(__('From the plans of active customers')),
            ] : []),
        ];
    }
}
