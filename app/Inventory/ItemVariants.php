<?php

namespace App\Inventory;

use App\Documents\DocumentUrls;
use App\Metadata\DataTranslations;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The variants page of an item (Aga, 2026-12-22): choose the attributes that apply to the
 * item, then one row per variant: its name, a value for each attribute (several where the
 * attribute allows it), a barcode and a price on one or more price lists. A variant's code is
 * the item's code and its name (ZANIX-ERP-STARTER); left without a name, the name is its
 * values ("Red / L"). Every variant is an ordinary item, saved through DocumentService.
 */
class ItemVariants
{
    public function __construct(private readonly DocumentService $documents, private readonly ItemUsage $usage) {}

    /** @return array<string, mixed> what the page shows; prices only to a user who may read them */
    public function page(Document $item, bool $withPrices = true): array
    {
        $chosen = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $item->getKey()])->orderBy('idx')->get(['attribute_id', 'attribute_value']);
        $variants = Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $item->getKey())->orderBy('id')->get();
        $values = DB::table('item_variant_attributes')->where('parent_type', 'item')->whereIn('parent_id', $variants->modelKeys())->get()->groupBy('parent_id');
        $barcodes = DB::table('item_barcodes')->where('parent_type', 'item')->whereIn('parent_id', $variants->modelKeys())->get()->groupBy('parent_id');
        $prices = ! $withPrices ? collect() : DB::table('item_prices as p')->join('price_lists as l', 'l.id', '=', 'p.price_list_id')
            ->leftJoin('uoms as u', 'u.id', '=', 'p.uom_id')->whereIn('p.item_id', [...$variants->modelKeys(), $item->getKey()])->orderBy('l.price_list_name')->orderByRaw('p.uom_id nulls first')->orderByRaw('p.valid_from nulls first')->orderBy('p.id')
            ->get(['p.id', 'p.item_id', 'p.price_list_id', 'p.uom_id', 'p.valid_from', 'l.price_list_name', 'p.price_list_rate', 'u.uom_name'])->groupBy('item_id');
        $unitNames = DataTranslations::map('uom', 'uom_name');
        $unit = fn (int $id) => ['id' => $id, 'name' => $unitNames[$id] ?? (string) DB::table('uoms')->where('id', $id)->value('uom_name')];
        // A price without a unit is for the variant's stock unit, which is named only where it isn't the main item's.
        $shown = fn (object $p, int $stock) => ['list' => $p->price_list_name, 'unit' => ($uom = (int) $p->uom_id ?: $stock) !== $stock || $stock !== (int) $item->stock_uom_id ? $unit($uom)['name'] : null, 'rate' => self::plain((string) $p->price_list_rate)];
        $units = DB::table('item_uoms')->where('parent_type', 'item')->whereIn('parent_id', $variants->modelKeys())->orderBy('idx')->get(['parent_id', 'uom_id'])->groupBy('parent_id');
        $usage = $this->usage->of($variants->map(fn (Document $v) => (int) $v->getKey())->all());
        $used = $values->flatten(1)->pluck('attribute_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        return [
            'attributes' => $this->attributes(),
            'chosen' => $chosen->map(fn ($c) => (int) $c->attribute_id)->all(),
            'used' => $used,
            'priceLists' => DB::table('price_lists as l')->join('currencies as c', 'c.id', '=', 'l.currency_id')->where('l.is_enabled', true)
                ->orderBy('l.price_list_name')->get(['l.id', 'l.price_list_name', 'c.code'])
                ->map(fn ($l) => ['id' => (int) $l->id, 'name' => $l->price_list_name, 'currency' => $l->code])->all(),
            // What a price can be for: the stock unit, or one of the item's other units (a set).
            'stockUnit' => $unit((int) $item->stock_uom_id)['name'],
            'units' => array_map($unit, array_keys(VariantUnits::of((int) $item->getKey()))),
            'variants' => $variants->map(fn (Document $v) => [
                'id' => (int) $v->getKey(), 'code' => $v->name, 'name' => $v->item_name, 'url' => DocumentUrls::edit('item', $v->getKey()),
                'enabled' => (bool) $v->is_enabled,
                // Why it can't be deleted, if it can't.
                'usedIn' => isset($usage[$v->getKey()]) ? ItemDeletion::reason($usage[$v->getKey()]) : null,
                'values' => ($values[$v->getKey()] ?? collect())->mapWithKeys(fn ($r) => [(int) $r->attribute_id => (string) $r->attribute_value])->all(),
                'barcode' => ($barcodes[$v->getKey()] ?? collect())->pluck('barcode')->join(', '),
                'prices' => ($prices[$v->getKey()] ?? collect())->map(fn ($p) => ['id' => (int) $p->id, 'from' => $p->valid_from ? substr((string) $p->valid_from, 0, 10) : null] + $shown($p, (int) $v->stock_uom_id))->values()->all(),
                // Its own units: they can differ from the main item's.
                'stockUnit' => $unit((int) $v->stock_uom_id),
                'units' => ($units[$v->getKey()] ?? collect())->map(fn ($r) => $unit((int) $r->uom_id))->values()->all(),
                // The main item's prices it sells at, where it has none of its own (PriceLookup).
                'inherited' => array_map(fn ($p) => $shown($p, (int) $v->stock_uom_id), self::inherited(
                    self::today($prices[$item->getKey()] ?? [], (int) $v->stock_uom_id),
                    self::today($prices[$v->getKey()] ?? [], (int) $v->stock_uom_id),
                    [0, ...($units[$v->getKey()] ?? collect())->map(fn ($r) => (int) $r->uom_id)->all()],
                )),
            ])->all(),
        ];
    }

    /**
     * Saves the attributes chosen for the item and the new variants, with their barcodes and
     * prices: all of it, or nothing and a message on each row that needs one.
     *
     * @param  list<int>  $attributeIds
     * @param  list<array{name?: ?string, values?: array<int|string, string|list<string>|null>, barcode?: ?string, prices?: list<array{price_list_id?: mixed, uom_id?: mixed, rate?: mixed}>}>  $rows
     * @return int how many variants were made
     */
    public function save(Document $item, array $attributeIds, array $rows, User $user): int
    {
        return DB::transaction(function () use ($item, $attributeIds, $rows, $user) {
            $attributeIds = array_values(array_unique(array_map('intval', $attributeIds)));
            if ($attributeIds === []) {
                throw ValidationException::withMessages(['attributes' => __('Choose at least one attribute for the variants, for example Size or Plan.')]);
            }

            // The item becomes (or stays) a template with these attributes. Every value of each is offered here,
            // so a value typed on the item's own Attributes table (the old way to limit them) is cleared.
            try {
                $item = $this->documents->update($item, ['has_variants' => true, 'attributes' => array_map(fn (int $id) => ['attribute_id' => $id, 'attribute_value' => null], $attributeIds)], $user);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['attributes' => collect($e->errors())->flatten()->first()]);
            }

            $definitions = DB::table('item_attributes')->whereIn('id', $attributeIds)->get()->keyBy('id');
            $allValues = DB::table('item_attribute_values')->where('parent_type', 'item_attribute')->whereIn('parent_id', $attributeIds)->orderBy('idx')->get()->groupBy('parent_id');
            $errors = [];
            $made = 0;
            foreach (array_values($rows) as $i => $row) {
                $values = $this->values($attributeIds, $definitions, $allValues, (array) ($row['values'] ?? []));
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '' && collect($values)->filter()->isEmpty() && blank($row['barcode'] ?? null)) {
                    continue; // an empty row
                }
                $auto = implode(' / ', array_filter($values));
                $variant = [
                    'name' => $this->code($item->name, $name, $values, $allValues),
                    'item_name' => $item->item_name.' ('.($name !== '' ? $name : $auto).')',
                    'variant_of_id' => $item->getKey(),
                    'item_group_id' => $item->item_group_id, 'brand_id' => $item->brand_id, 'stock_uom_id' => $item->stock_uom_id,
                    'is_stock_item' => $item->is_stock_item, 'valuation_method' => $item->valuation_method,
                    'has_batch_no' => $item->has_batch_no, 'has_serial_no' => $item->has_serial_no, 'description' => $item->description,
                    'uoms' => $this->documents->rows($item, 'uoms')->map(fn ($r) => ['uom_id' => $r->uom_id, 'conversion_factor' => (string) $r->conversion_factor])->all(),
                    'attributes' => array_map(fn (int $id) => ['attribute_id' => $id, 'attribute_value' => $values[$id]], $attributeIds),
                    'barcodes' => filled($row['barcode'] ?? null) ? [['barcode' => trim((string) $row['barcode'])]] : [],
                ];
                try {
                    $created = $this->documents->create(DocType::named('item'), $variant, $user);
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $key => $messages) {
                        // The item's own row numbers ("Row 1:" of its barcodes or attributes) mean nothing on this page.
                        $errors[match (true) {
                            str_starts_with($key, 'barcodes') => "rows.{$i}.barcode",
                            $key === 'attributes' || str_starts_with($key, 'attributes.') => "rows.{$i}.values",
                            default => "rows.{$i}.name",
                        }] = preg_replace('/^[^:]{1,20}\d+:\s*/u', '', $messages[0]) ?? $messages[0];
                    }

                    continue;
                }
                foreach (array_values((array) ($row['prices'] ?? [])) as $j => $price) {
                    if (blank($price['price_list_id'] ?? null) && blank($price['rate'] ?? null)) {
                        continue;
                    }
                    try {
                        $this->documents->create(DocType::named('item_price'), ['item_id' => $created->getKey(), 'price_list_id' => $price['price_list_id'] ?? null, 'uom_id' => ($price['uom_id'] ?? null) ?: null, 'price_list_rate' => $price['rate'] ?? null], $user);
                    } catch (ValidationException $e) {
                        $errors["rows.{$i}.prices.{$j}"] = collect($e->errors())->flatten()->first();
                    }
                }
                $made++;
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            return $made;
        });
    }

    /**
     * One price for several variants at once, for the stock unit or a set: changes the price each has
     * today in that list and unit, or adds one. No unit is the main item's stock unit, also for a variant
     * that is counted in another one. All of them, or none and why.
     *
     * @param  list<int>  $ids
     */
    public function price(Document $item, array $ids, array $price, User $user): int
    {
        return DB::transaction(function () use ($item, $ids, $price, $user) {
            $variants = Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $item->getKey())->whereIn('id', $ids)->orderBy('id')->get();
            $chosen = (int) ($price['uom_id'] ?? 0) ?: (int) $item->stock_uom_id;
            foreach ($variants as $variant) {
                $unit = $chosen === (int) $variant->stock_uom_id ? 0 : $chosen;
                $existing = self::inUse($variant, (int) ($price['price_list_id'] ?? 0), $unit);
                try {
                    $existing
                        ? $this->documents->update($existing, ['price_list_rate' => $price['rate'] ?? null], $user)
                        : $this->documents->create(DocType::named('item_price'), ['item_id' => $variant->getKey(), 'price_list_id' => $price['price_list_id'] ?? null, 'uom_id' => $unit ?: null, 'price_list_rate' => $price['rate'] ?? null], $user);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['price' => collect($e->errors())->flatten()->first()]);
                }
            }

            return $variants->count();
        });
    }

    /**
     * One variant's own prices, as edited on its row: changed, added and taken off. They are the same
     * records as under Item Price, so invoices and tills follow. All of it, or none and why, per row.
     *
     * @param  list<array{id?: mixed, was?: mixed, price_list_id?: mixed, uom_id?: mixed, rate?: mixed}>  $rows
     * @param  list<int>  $removed
     */
    public function savePrices(Document $variant, array $rows, array $removed, User $user): void
    {
        DB::transaction(function () use ($variant, $rows, $removed, $user) {
            $own = Document::for(DocType::named('item_price'))->newQuery()->where('item_id', $variant->getKey())->get()->keyBy('id');
            foreach ($own->only($removed) as $price) {
                $this->documents->delete($price, $user);
            }

            $errors = [];
            foreach (array_values($rows) as $i => $row) {
                $rate = $row['rate'] ?? null;
                try {
                    if (filled($row['id'] ?? null)) {
                        // One taken off by someone else meanwhile isn't brought back unseen.
                        $price = $own->except($removed)->find((int) $row['id']) ?? throw ValidationException::withMessages(['id' => __('This price was removed meanwhile. Reload the page.')]);
                        // Left as it was shown: someone else may have changed it since, and theirs stays.
                        $was = $row['was'] ?? $price->price_list_rate;
                        if (! Decimal::is($rate) || ! Decimal::is($was) || bccomp((string) $rate, (string) $was, 3) !== 0) {
                            $this->documents->update($price, ['price_list_rate' => $rate], $user);
                        }
                    } elseif (filled($row['price_list_id'] ?? null) || filled($rate)) {
                        // It would be saved and never used: the one in use, from a date, comes first.
                        if (self::inUse($variant, (int) ($row['price_list_id'] ?? 0), (int) ($row['uom_id'] ?? 0))) {
                            throw ValidationException::withMessages(['price_list_id' => __('This variant already has a price in this list for this unit. Change that one instead.')]);
                        }
                        $this->documents->create(DocType::named('item_price'), ['item_id' => $variant->getKey(), 'price_list_id' => $row['price_list_id'] ?? null, 'uom_id' => ($row['uom_id'] ?? null) ?: null, 'price_list_rate' => $rate], $user);
                    }
                } catch (ValidationException $e) {
                    $errors["prices.{$i}"] = collect($e->errors())->flatten()->first();
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        });
    }

    /** An item's own price in use today in a list (PriceLookup), for a unit or (0) its stock unit: one without a unit comes first. */
    public static function inUse(Document $variant, int $list, int $unit): ?Document
    {
        $today = fn (?int $uom) => Document::for(DocType::named('item_price'))->newQuery()->where(['item_id' => $variant->getKey(), 'price_list_id' => $list, 'uom_id' => $uom])
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()->toDateString()))->orderByRaw('valid_from desc nulls last')->first();

        return $unit && $unit !== (int) $variant->stock_uom_id ? $today($unit) : ($today(null) ?? $today((int) $variant->stock_uom_id));
    }

    /**
     * The price in use today for each price list and unit (0: the stock unit), as PriceLookup finds it.
     *
     * @param  iterable<object>  $prices  one item's, oldest first
     * @return array<int, array<int, object>>
     */
    private static function today(iterable $prices, int $stockUom): array
    {
        $today = [];
        foreach ($prices as $p) {
            $unit = (int) $p->uom_id === $stockUom ? 0 : (int) $p->uom_id;
            $before = $today[(int) $p->price_list_id][$unit] ?? null;
            // One without a unit comes before one for the stock unit.
            if (($p->valid_from === null || substr((string) $p->valid_from, 0, 10) <= now()->toDateString()) && ! ($before && $before->uom_id === null && $p->uom_id !== null)) {
                $today[(int) $p->price_list_id][$unit] = $p;
            }
        }

        return $today;
    }

    /**
     * @param  list<int>  $has  the variant's units (0: its stock unit)
     * @return list<object> the main item's prices that a variant with these own ones sells at
     */
    private static function inherited(array $main, array $own, array $has): array
    {
        $out = [];
        foreach ($main as $list => $units) {
            foreach ($units as $unit => $price) {
                // Its own piece price also prices its sets.
                if (in_array($unit, $has, true) && ! isset($own[$list][0]) && ! isset($own[$list][$unit])) {
                    $out[] = $price;
                }
            }
        }

        return $out;
    }

    /** A stored amount as typed: 150, not 150.000. */
    private static function plain(string $amount): string
    {
        return str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount;
    }

    /** @return list<array{id: int, name: string, several: bool, values: list<array{value: string, code: ?string}>}> every attribute, to choose from */
    private function attributes(): array
    {
        $names = DataTranslations::map('item_attribute', 'attribute_name');
        $values = DB::table('item_attribute_values')->where('parent_type', 'item_attribute')->orderBy('idx')->get()->groupBy('parent_id');

        return DB::table('item_attributes')->orderBy('attribute_name')->get()->map(fn ($a) => [
            'id' => (int) $a->id, 'name' => $names[(int) $a->id] ?? $a->attribute_name, 'several' => (bool) $a->allows_several,
            'values' => ($values[$a->id] ?? collect())->map(fn ($v) => ['value' => $v->attribute_value, 'code' => $v->abbreviation ?: null])->values()->all(),
        ])->all();
    }

    /**
     * A row's value for each attribute as stored: several values (where allowed) in the attribute's
     * own order, separated by commas; a value typed in another case takes the attribute's spelling.
     *
     * @return array<int, string> attribute id => value ('' when none)
     */
    private function values(array $attributeIds, $definitions, $allValues, array $given): array
    {
        $out = [];
        foreach ($attributeIds as $id) {
            $known = ($allValues[$id] ?? collect())->pluck('attribute_value');
            $picked = collect(is_array($given[$id] ?? null) ? $given[$id] : explode(',', (string) ($given[$id] ?? '')))
                ->map(fn ($v) => trim((string) $v))->filter()->unique(fn ($v) => mb_strtolower($v));
            if (! ($definitions[$id]->allows_several ?? false)) {
                $picked = $picked->take(1);
            }
            $ordered = $known->filter(fn ($k) => $picked->contains(fn ($p) => mb_strtolower($p) === mb_strtolower($k)))->values();
            // Values that aren't the attribute's are kept as typed, so the item's checks can name them.
            $out[$id] = $ordered->concat($picked->reject(fn ($p) => $known->contains(fn ($k) => mb_strtolower($k) === mb_strtolower($p))))->join(', ');
        }

        return $out;
    }

    /** The item's code and the variant's name (ZANIX-ERP-STARTER); without a name, its values' short codes, or the values (SHIRT-RED-L). */
    private function code(string $itemCode, string $name, array $values, $allValues): string
    {
        if ($name === '') {
            $codes = [];
            foreach ($values as $id => $value) {
                foreach (array_filter(array_map('trim', explode(',', $value))) as $part) {
                    $code = ($allValues[$id] ?? collect())->first(fn ($v) => mb_strtolower($v->attribute_value) === mb_strtolower($part))?->abbreviation;
                    $codes[] = filled($code) ? $code : $part;
                }
            }
            $name = implode(' ', $codes);
        }

        $slug = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', $name) ?? '', '-');

        return $itemCode.'-'.($slug !== '' ? mb_strtoupper($slug) : 'VARIANT');
    }
}
