<?php

namespace App\Selling;

use Illuminate\Support\Facades\DB;

/** The territory tree (spec §6.3): a territory with the zones inside it, or with the territories above it. */
final class Territories
{
    /** @return list<int> the territory and every territory inside it, at any depth */
    public static function withZones(int $id): array
    {
        $ids = [$id];
        for ($level = [$id], $guard = 0; $level && $guard < 50; $guard++) {
            $level = array_values(array_diff(DB::table('territories')->whereIn('parent_territory_id', $level)->pluck('id')->map(fn ($v) => (int) $v)->all(), $ids));
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    /** @return list<int> the territory and the territories above it (a rule for Erbil also covers its zones) */
    public static function withParents(?int $id): array
    {
        $ids = [];
        while ($id && ! in_array($id, $ids, true) && count($ids) < 50) {
            $ids[] = $id;
            $id = (int) DB::table('territories')->where('id', $id)->value('parent_territory_id');
        }

        return $ids;
    }

    /** The sales documents that carry a territory (spec §6.3). */
    public const DOCUMENTS = ['quotations', 'sales_orders', 'delivery_notes', 'sales_invoices'];

    /**
     * Documents saved without a territory take their customer's (all of them, or
     * one customer's), as new ones do when saved. A territory chosen on a
     * document is kept.
     *
     * @return int documents filled
     */
    public static function fillFromCustomers(?int $customerId = null): int
    {
        $filled = 0;
        foreach (self::DOCUMENTS as $table) {
            $filled += DB::table($table)->whereNull('territory_id')
                ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
                ->whereExists(fn ($q) => $q->from('customers')->whereColumn('customers.id', "{$table}.customer_id")->whereNotNull('customers.territory_id'))
                ->update(['territory_id' => DB::raw("(select territory_id from customers where customers.id = {$table}.customer_id)")]);
        }

        return $filled;
    }
}
