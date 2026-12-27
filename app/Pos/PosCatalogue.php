<?php

namespace App\Pos;

use App\Audit\Activity;
use Illuminate\Support\Facades\DB;

/**
 * What a till keeps in the browser so scanning needs no server call (spec
 * §6.4): every item it can sell, its barcodes and its price in the till's
 * price list. Fetched once, then only what changed since.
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
            ->merge(DB::table('item_barcodes')->where('parent_type', 'item')->where('updated_at', '>', $since)->pluck('parent_id'))->unique()->values() : null;

        $items = DB::table('items')->join('uoms', 'uoms.id', '=', 'items.stock_uom_id')
            ->where('items.has_variants', false)->when($changedItems !== null, fn ($q) => $q->whereIn('items.id', $changedItems))
            ->get(['items.*', 'uoms.uom_name']);

        // The newest valid price per item (its own, else its template's), in the stock unit.
        $prices = DB::table('item_prices')->where('price_list_id', $listId)->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $today))
            ->orderByRaw('valid_from asc nulls first')->get(['item_id', 'uom_id', 'price_list_rate'])
            ->reduce(function (array $map, $p) use ($items) {
                $stockUom = $items->firstWhere('id', $p->item_id)?->stock_uom_id;
                if ($p->uom_id === null || (int) $p->uom_id === (int) $stockUom || $stockUom === null) {
                    $map[$p->item_id] = (string) $p->price_list_rate;
                }

                return $map;
            }, []);
        $barcodes = DB::table('item_barcodes')->where('parent_type', 'item')->whereIn('parent_id', $items->pluck('id'))->get(['parent_id', 'barcode'])->groupBy('parent_id');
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
                'barcodes' => $barcodes->get($item->id, collect())->pluck('barcode')->values()->all(),
                'uom' => $item->uom_name,
                'price' => $prices[$item->id] ?? ($item->variant_of_id ? ($prices[$item->variant_of_id] ?? null) : null),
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
