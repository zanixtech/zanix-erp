<?php

namespace App\Selling;

use Illuminate\Support\Facades\DB;

/** "Who delivers?" on a sales invoice and a delivery note: one of the company's sales vans, or nobody when the customer collects. */
final class DeliveryVan
{
    /** @return array<string, string> what is wrong with the van chosen */
    public static function errors(array $data): array
    {
        $fits = blank($data['delivery_van_id'] ?? null)
            || DB::table('warehouses')->where(['id' => $data['delivery_van_id'], 'company_id' => $data['company_id'] ?? null, 'is_van' => true, 'is_group' => false])->exists();

        return $fits ? [] : ['delivery_van_id' => __('Who delivers must be one of this company\'s sales vans. Choose a van from the list, or leave it empty when the customer collects.')];
    }

    /** "Van 1, Driver A" */
    public static function label(?string $van, ?string $driver): ?string
    {
        return blank($van) ? null : implode(', ', array_filter([$van, $driver]));
    }
}
