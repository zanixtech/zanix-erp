<?php

namespace App\Pos;

use App\Audit\Activity;
use App\Metadata\DataTranslations;
use Illuminate\Support\Facades\DB;

/**
 * What a till keeps in the browser so scanning needs no server call (spec
 * §6.4): every item it can sell, its units, its barcodes and its prices in the
 * till's price list. Fetched once, then only what changed since.
 */
class PosCatalogue
{
    /** @return array{version: string, items: list<array<string, mixed>>, full: bool} */
    public function build(object $profile, string $locale, ?string $since = null): array
    {
        $listId = $profile->price_list_id ?: DB::table('price_lists')->where(['selling' => true, 'is_enabled' => true])->orderBy('id')->value('id');
        $today = now()->toDateString();
        $changedItems = $since ? DB::table('items')->where('updated_at', '>', $since)->pluck('id')
            ->merge(DB::table('item_prices')->where('price_list_id', $listId)->where('updated_at', '>', $since)->pluck('item_id'))
            // Any change to the item's own page, a barcode or unit taken off included.
            ->merge(DB::table('document_activities as a')->join('doc_types as t', 't.id', '=', 'a.doc_type_id')->where('t.name', 'item')->where('a.created_at', '>=', $since)->pluck('a.document_id'))
            ->merge(DB::table('item_barcodes')->where('parent_type', 'item')->where('updated_at', '>', $since)->pluck('parent_id'))->unique()->values() : null;

        // A variant without its own price takes its main item's, so it changes with it.
        $items = DB::table('items')->join('uoms', 'uoms.id', '=', 'items.stock_uom_id')
            ->where('items.has_variants', false)->when($changedItems !== null, fn ($q) => $q->where(fn ($q) => $q->whereIn('items.id', $changedItems)->orWhereIn('items.variant_of_id', $changedItems)))
            ->get(['items.*', 'uoms.uom_name']);

        // The newest valid price of each item and unit (0: no unit, so per stock unit).
        $prices = [];
        foreach (DB::table('item_prices')->where('price_list_id', $listId)->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $today))
            ->orderByRaw('valid_from asc nulls first')->get(['item_id', 'uom_id', 'price_list_rate']) as $p) {
            $prices[(int) $p->item_id][(int) $p->uom_id] = (string) $p->price_list_rate;
        }
        $barcodes = DB::table('item_barcodes')->where('parent_type', 'item')->whereIn('parent_id', $items->pluck('id'))->orderBy('idx')->get(['parent_id', 'uom_id', 'barcode'])->groupBy('parent_id');
        // The other units it sells in (Set = 6), each with its price and barcodes.
        $units = DB::table('item_uoms as u')->join('uoms', 'uoms.id', '=', 'u.uom_id')->where(['u.parent_type' => 'item', 'uoms.is_enabled' => true])->whereIn('u.parent_id', $items->pluck('id'))
            ->orderBy('u.idx')->get(['u.parent_id', 'u.uom_id', 'u.conversion_factor', 'uoms.uom_name'])->groupBy('parent_id');
        $unitNames = DataTranslations::map('uom', 'uom_name', $locale);
        $codes = fn (object $item, ?int $uom) => $barcodes->get($item->id, collect())->filter(fn ($b) => ($b->uom_id === null ? null : (int) $b->uom_id) === $uom)->pluck('barcode')->values()->all();
        // Names in the cashier's language, in one query.
        $names = DB::table('data_translations')->where(['doc_type' => 'item', 'fieldname' => 'item_name', 'locale' => $locale])
            ->whereIn('doc_id', $items->pluck('id'))->pluck('value', 'doc_id');

        return [
            'version' => now()->toIso8601String(),
            'full' => $since === null,
            // Items deleted since: the till forgets them.
            'removed' => $since === null ? [] : DB::table('document_activities as a')->join('doc_types as t', 't.id', '=', 'a.doc_type_id')
                ->where(['t.name' => 'item', 'a.action' => Activity::Deleted->value])->where('a.created_at', '>=', $since)->pluck('a.document_id')->map(fn ($id) => (int) $id)->all(),
            'items' => $items->map(fn ($item) => [
                'id' => (int) $item->id,
                'code' => $item->name,
                'name' => (string) ($names[$item->id] ?? $item->item_name),
                'barcodes' => $codes($item, null),
                'uom' => $unitNames[(int) $item->stock_uom_id] ?? $item->uom_name,
                'price' => self::price($prices, $item),
                'units' => $units->get($item->id, collect())->map(fn ($u) => [
                    'id' => (int) $u->uom_id, 'name' => $unitNames[(int) $u->uom_id] ?? $u->uom_name, 'factor' => (float) $u->conversion_factor,
                    'price' => self::price($prices, $item, (int) $u->uom_id, (string) $u->conversion_factor), 'barcodes' => $codes($item, (int) $u->uom_id),
                ])->values()->all(),
                'enabled' => (bool) $item->is_enabled,
                'batch' => (bool) $item->has_batch_no,  // the server picks the batch, earliest expiry first
                'serial' => (bool) $item->has_serial_no, // sold by scanning the serial number
            ])->values()->all(),
            // The company's default sales taxes, so a sale made offline still adds them (rates per item are applied when it syncs).
            'taxes' => $this->taxes((int) $profile->company_id),
            // Serial numbers in stock at the till's warehouse: scanning one adds its item with that serial. Always sent whole.
            'serials' => DB::table('serial_nos')->where(['warehouse_id' => $profile->warehouse_id, 'status' => 'Active'])->get(['serial_no', 'item_id'])
                ->map(fn ($s) => [$s->serial_no, (int) $s->item_id])->all(),
        ];
    }

    /**
     * The same answer as PriceLookup, from prices already read: the unit's own price, else the stock unit's
     * times what the unit holds; the item's own prices before its main item's.
     *
     * @param  array<int, array<int, string>>  $prices  item => unit (0: none) => price
     */
    private static function price(array $prices, object $item, ?int $uom = null, string $factor = '1'): ?string
    {
        foreach (array_filter([(int) $item->id, (int) $item->variant_of_id]) as $id) {
            $own = $prices[$id] ?? [];
            if ($uom !== null && isset($own[$uom])) {
                return $own[$uom];
            }
            if (($base = $own[0] ?? $own[(int) $item->stock_uom_id] ?? null) !== null) {
                return $uom === null ? $base : bcadd(bcmul($base, $factor, 9), '0.0005', 3);
            }
        }

        return null;
    }

    /** @return list<array{rate: string, included: bool}> */
    private function taxes(int $companyId): array
    {
        if (! DB::table('companies')->where('id', $companyId)->value('taxes_enabled')) {
            return [];
        }
        $template = DB::table('tax_templates')->where(['company_id' => $companyId, 'tax_type' => 'Sales', 'is_default' => true, 'is_enabled' => true])->value('id');

        return $template ? DB::table('tax_template_rows')->where(['parent_type' => 'tax_template', 'parent_id' => $template])->orderBy('idx')->get(['rate', 'included_in_price'])
            ->map(fn ($r) => ['rate' => (string) $r->rate, 'included' => (bool) $r->included_in_price])->all() : [];
    }
}
