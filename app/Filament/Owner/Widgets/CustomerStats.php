<?php

namespace App\Filament\Owner\Widgets;

use App\Owner\OwnerDashboard;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** The owner dashboard's headline numbers (spec §8.2): active customers, trials and those ending, read-only, new this month, monthly revenue. */
class CustomerStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $stats = app(OwnerDashboard::class)->stats();
        $money = fn (float $amount) => '$'.number_format($amount, 2);

        return [
            Stat::make(__('Active customers'), (string) $stats['active']),
            Stat::make(__('On trial'), (string) $stats['trial'])->description(trans_choice('{0} none end this week|{1} 1 ends this week|[2,*] :count end this week', $stats['endingSoon'], ['count' => $stats['endingSoon']])),
            Stat::make(__('Read-only'), (string) $stats['readOnly'])->description(__('Trial over or not renewed')),
            Stat::make(__('New this month'), (string) $stats['newThisMonth']),
            // Money is for the owner and finance only (spec §8.7): the service leaves it out for support.
            ...(isset($stats['money']) ? [
                Stat::make(__('Received this month'), $money($stats['money']['receivedThisMonth']))
                    ->description(__('Last month: $:amount', ['amount' => number_format($stats['money']['receivedLastMonth'], 2)])),
                Stat::make(__('Expected per month'), $money($stats['money']['expectedPerMonth']))->description(__('From the plans of active customers')),
            ] : []),
        ];
    }
}
