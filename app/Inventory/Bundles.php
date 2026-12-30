<?php

namespace App\Inventory;

use Illuminate\Support\Facades\DB;

/**
 * What a product bundle (spec §6.2) takes out of stock: the bundle has no stock of its own, its items leave
 * and come back instead. Its services keep none, so a bundle of only services is sold as a service itself.
 */
final class Bundles
{
    public static function is(int $itemId): bool
    {
        return self::parts($itemId) !== null;
    }

    /** @return array<int, string>|null item id => quantity (stock unit) in one bundle; of what keeps stock in it; null when nothing does, or the item isn't a bundle in use */
    public static function parts(int $itemId): ?array
    {
        $bundle = DB::table('product_bundles')->where(['item_id' => $itemId, 'is_enabled' => true])->value('id');

        if ($bundle === null) {
            return null;
        }

        // Added up: imported bundles can list an item twice.
        $parts = [];
        foreach (DB::table('product_bundle_items as b')->join('items as i', 'i.id', '=', 'b.item_id')->where(['b.parent_type' => 'product_bundle', 'b.parent_id' => $bundle, 'i.is_stock_item' => true])
            ->orderBy('b.idx')->get(['b.item_id', 'b.qty']) as $row) {
            $parts[(int) $row->item_id] = bcadd($parts[(int) $row->item_id] ?? '0', (string) $row->qty, 6);
        }

        return $parts ?: null;
    }
}
