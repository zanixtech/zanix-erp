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
}
