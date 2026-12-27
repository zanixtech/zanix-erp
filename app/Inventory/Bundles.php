<?php

namespace App\Inventory;

use Illuminate\Support\Facades\DB;

/** What a product bundle (spec §6.2) holds: the bundle has no stock of its own, its items leave and come back instead. */
final class Bundles
{
    public static function is(int $itemId): bool
    {
        return DB::table('product_bundles')->where(['item_id' => $itemId, 'is_enabled' => true])->exists();
    }

    /** @return array<int, string>|null item id => quantity (stock unit) in one bundle; null when the item isn't a bundle in use */
    public static function parts(int $itemId): ?array
    {
        $bundle = DB::table('product_bundles')->where(['item_id' => $itemId, 'is_enabled' => true])->value('id');

        if ($bundle === null) {
            return null;
        }

        // Added up: imported bundles can list an item twice.
        $parts = [];
        foreach (DB::table('product_bundle_items')->where(['parent_type' => 'product_bundle', 'parent_id' => $bundle])->orderBy('idx')->get(['item_id', 'qty']) as $row) {
            $parts[(int) $row->item_id] = bcadd($parts[(int) $row->item_id] ?? '0', (string) $row->qty, 6);
        }

        return $parts;
    }
}
