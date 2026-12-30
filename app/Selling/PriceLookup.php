<?php

namespace App\Selling;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An item's price in a price list on a date (spec §6.3). A price for the
 * exact unit wins; otherwise the stock-unit price times the unit's
 * conversion factor. A variant without its own price uses its template's.
 */
class PriceLookup
{
    /** The list used when a customer or supplier has none of their own: the first one enabled. */
    public static function mainList(bool $selling = true): ?int
    {
        $id = DB::table('price_lists')->where([$selling ? 'selling' : 'buying' => true, 'is_enabled' => true])->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return ?array{rate: string, from: string} from = item, unit or template */
    public function rate(int $itemId, int $priceListId, ?int $uomId, string $date): ?array
    {
        $date = Carbon::parse($date)->toDateString();
        $item = DB::table('items')->find($itemId);
        if (! $item) {
            return null;
        }
        $uomId ??= (int) $item->stock_uom_id;

        foreach (array_filter([$item->id, $item->variant_of_id]) as $i => $candidate) {
            $price = fn (?int $uom) => DB::table('item_prices')->where(['item_id' => $candidate, 'price_list_id' => $priceListId])
                ->where(fn ($q) => $uom ? $q->where('uom_id', $uom) : $q->whereNull('uom_id'))
                ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date))
                ->orderByRaw('valid_from desc nulls last')->value('price_list_rate');

            if ($uomId !== (int) $item->stock_uom_id && ($exact = $price($uomId)) !== null) {
                return ['rate' => (string) $exact, 'from' => $i ? 'template' : 'unit'];
            }
            $base = $price(null) ?? $price((int) $item->stock_uom_id);
            if ($base !== null) {
                $factor = $uomId === (int) $item->stock_uom_id ? '1'
                    : (string) (DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $uomId])->value('conversion_factor') ?? '1');

                return ['rate' => bcadd(bcmul((string) $base, $factor, 9), '0.0005', 3), 'from' => $i ? 'template' : 'item'];
            }
        }

        return null;
    }
}
