<?php

namespace App\Tenancy;

use App\Enums\TenantStatus;

/** The note at the top of every page about the customer's status (spec §8.1–8.3), or null. */
final class TenantBanner
{
    public static function text(): ?string
    {
        $access = app(TenantAccess::class);
        $tenant = $access->tenant();
        if (! $tenant) {
            return null;
        }
        if (! $access->writable()) {
            return $access->message();
        }
        if ($tenant->status === TenantStatus::Trial && $tenant->trial_ends_at) {
            $days = (int) ceil(now()->diffInDays($tenant->trial_ends_at, false));

            return $days <= 7 ? trans_choice('{0,1} Your free trial ends today. Contact Zanix to choose a plan.|[2,*] Your free trial ends in :days days. Contact Zanix to choose a plan.', max($days, 0), ['days' => $days]) : null;
        }

        return null;
    }
}
