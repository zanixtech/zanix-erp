<?php

namespace App\Selling;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Why a line has no price, in words the user can act on (spec §6.3): shown under the empty rate and when submitting. */
final class MissingPrice
{
    public function __construct(private readonly PriceLookup $prices) {}

    /** @param int $currencyId the document's currency */
    public function reason(int $itemId, ?int $priceListId, ?int $uomId, string $date, int $currencyId): ?string
    {
        $item = DB::table('items')->find($itemId);
        $list = $priceListId ? DB::table('price_lists')->find($priceListId) : null;
        if (! $item) {
            return null;
        }
        if (! $list) {
            return __('There is no price list to take the price from. Type the rate.');
        }
        $uomId ??= (int) $item->stock_uom_id;
        $names = ['item' => $item->item_name, 'list' => $list->price_list_name];

        if ($this->prices->rate($itemId, $priceListId, $uomId, $date)) {
            if ((int) $list->currency_id === $currencyId) {
                return __(':item has a price in :list now. Save again to use it, or type the rate.', $names); // added since the draft was saved
            }

            // It has a price, in a currency that can't be changed into the document's.
            return __(':item has a price in :list, but there is no exchange rate from :from to :to. Add it under Accounting → Currency Exchange, or type the rate.', $names + [
                'from' => DB::table('currencies')->where('id', $list->currency_id)->value('code'), 'to' => DB::table('currencies')->where('id', $currencyId)->value('code'),
            ]);
        }

        $own = DB::table('item_prices')->whereIn('item_id', array_filter([$item->id, $item->variant_of_id]))->where('price_list_id', $priceListId)->get(['uom_id', 'valid_from']);
        if ($own->isNotEmpty()) {
            // Only a price for this unit (or for the stock unit, which others are converted from) will count once its date comes.
            $later = $own->filter(fn ($p) => $p->valid_from !== null && (string) $p->valid_from > $date
                && ($p->uom_id === null || in_array((int) $p->uom_id, [$uomId, (int) $item->stock_uom_id], true)))->min('valid_from');

            return $later
                ? __('The price of :item in :list only starts on :date. Type the rate, or change the date of that price.', $names + ['date' => Carbon::parse($later)->toDateString()])
                : __(':item has no price per :unit in :list. Type the rate, or add that price under Item Price.', $names + ['unit' => DB::table('uoms')->where('id', $uomId)->value('uom_name')]);
        }

        $others = DB::table('price_lists')->where('is_enabled', true)->where('id', '<>', $priceListId)->orderBy('id')->get(['id', 'price_list_name'])
            ->filter(fn ($l) => $this->prices->rate($itemId, (int) $l->id, $uomId, $date))->pluck('price_list_name');

        return $others->isEmpty()
            ? __(':item has no price in :list. Type the rate, or add its price under Item Price.', $names)
            : __(':item has no price in :list. It has one in :others. Type the rate, or add its price to :list.', $names + ['others' => $others->take(3)->implode(', ')]);
    }
}
