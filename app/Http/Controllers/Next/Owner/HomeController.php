<?php

namespace App\Http\Controllers\Next\Owner;

use App\Models\Tenant;
use App\Owner\OwnerDashboard;
use App\Support\Digits;
use Inertia\Inertia;
use Inertia\Response;

/** The owner portal's dashboard (spec §8.2): headline numbers, new customers per month, trials ending soon. */
final class HomeController
{
    public function show(OwnerDashboard $dashboard): Response
    {
        $stats = $dashboard->stats();
        $locale = app()->getLocale();
        $money = fn (float $amount) => '$'.number_format($amount, 2);

        $tiles = [
            'active' => $stats['active'],
            'trial' => $stats['trial'],
            'endingSoon' => $stats['endingSoon'],
            'endingSoonText' => trans_choice('{0} none end this week|{1} 1 ends this week|[2,*] :count end this week', $stats['endingSoon'], ['count' => $stats['endingSoon']]),
            'readOnly' => $stats['readOnly'],
            'newThisMonth' => $stats['newThisMonth'],
        ];
        // Money is for the owner and finance only (spec §8.7): for support the key is not sent at all.
        if (isset($stats['money'])) {
            $tiles['money'] = [
                'receivedThisMonth' => $money($stats['money']['receivedThisMonth']),
                'receivedLastMonth' => $money($stats['money']['receivedLastMonth']),
                'expectedPerMonth' => $money($stats['money']['expectedPerMonth']),
            ];
        }

        return Inertia::render('Owner/Home', [
            'stats' => $tiles,
            'signups' => array_map(fn (array $m) => [
                'month' => $m['month']->format('Y-m'),
                'label' => Digits::normalize($m['month']->copy()->locale($locale)->translatedFormat('M Y')),
                'count' => $m['count'],
            ], $dashboard->signups()),
            'trials' => $dashboard->trialsEnding()->map(fn (Tenant $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'address' => $t->subdomain(),
                'trialEnds' => $t->trial_ends_at?->toDateString(),
                'trialEndsIn' => $t->trial_ends_at ? Digits::normalize($t->trial_ends_at->copy()->locale($locale)->diffForHumans()) : null,
                'signedUp' => $t->created_at?->toDateString(),
            ])->values()->all(),
        ]);
    }
}
