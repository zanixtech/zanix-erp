<?php

namespace App\Selling;

use App\Models\Company;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Customer visits (Hunar, 2026-12-28): the distance between two places, and "check in before selling". */
final class Visits
{
    /** Metres between two points on the earth (haversine). */
    public static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * 6371000 * asin(min(1, sqrt($a)));
    }

    /**
     * With the company's "Check In Before Selling" on, a rep who records visits (may create
     * them, isn't an administrator) must be checked in at the customer. Office users, who
     * don't record visits, are never held up.
     */
    public static function requireCheckIn(int $companyId, ?int $customerId, string $field = 'customer_id'): void
    {
        $user = auth()->user();
        if (! $user instanceof User || $user->is_admin || ! $customerId || ! Company::query()->whereKey($companyId)->value('visit_required')) {
            return;
        }
        $type = DocType::query()->where('name', 'customer_visit')->first();
        if (! $type || ! app(Permissions::class)->can($user, $type, PermissionType::Create)) {
            return;
        }
        $open = DB::table('customer_visits')->where(['rep_id' => $user->getKey(), 'customer_id' => $customerId, 'company_id' => $companyId])->whereNull('checkout_at')->exists();
        if (! $open) {
            throw ValidationException::withMessages([$field => __('Check in at :customer first: your company asks reps to be checked in at the customer to sell, collect or deliver.', [
                'customer' => DB::table('customers')->where('id', $customerId)->value('customer_name')])]);
        }
    }
}
