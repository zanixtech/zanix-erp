<?php

namespace App\Inventory\Controllers;

use App\Accounting\Taxes\TaxAccounts;
use App\Inventory\Labels;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Items (spec §6.2): the code (document ID) and name are separate, an item
 * can have several barcodes, and other units convert to the stock unit.
 */
class ItemController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];

        $seen = [];
        foreach ($data['barcodes'] ?? [] as $i => $row) {
            $code = trim((string) ($row['barcode'] ?? ''));
            if (isset($seen[$code])) {
                $errors["barcodes.{$i}.barcode"] = __('Row :n: this barcode is already in row :first.', ['n' => $i + 1, 'first' => $seen[$code]]);

                continue;
            }
            $seen[$code] = $i + 1;

            $owner = DB::table('item_barcodes')->join('items', 'items.id', '=', 'item_barcodes.parent_id')
                ->where(['item_barcodes.parent_type' => 'item', 'item_barcodes.barcode' => $code])
                ->when($existing, fn ($q) => $q->where('items.id', '<>', $existing->getKey()))
                ->first(['items.name', 'items.item_name']);
            if ($owner) {
                $errors["barcodes.{$i}.barcode"] = __('Row :n: barcode :barcode belongs to item :code (:item). Each barcode is for one item.', ['n' => $i + 1, 'barcode' => $code, 'code' => $owner->name, 'item' => $owner->item_name]);
            }
        }

        $units = [];
        foreach ($data['uoms'] ?? [] as $i => $row) {
            $n = $i + 1;
            $uom = (int) ($row['uom_id'] ?? 0);
            if ($uom === (int) ($data['stock_uom_id'] ?? 0)) {
                $errors["uoms.{$i}.uom_id"] = __('Row :n: this is the stock unit already; its factor is always 1.', ['n' => $n]);
            } elseif (isset($units[$uom])) {
                $errors["uoms.{$i}.uom_id"] = __('Row :n: this unit is already in row :first.', ['n' => $n, 'first' => $units[$uom]]);
            }
            $units[$uom] = $n;

            if (! Decimal::is($row['conversion_factor'] ?? null) || bccomp((string) $row['conversion_factor'], '0', 9) <= 0) {
                $errors["uoms.{$i}.conversion_factor"] = __('Row :n: the conversion factor must be more than 0.', ['n' => $n]);
            }
        }

        $errors += $this->variantErrors($data, $existing);
        $errors += TaxAccounts::checkItemTaxes($data['taxes'] ?? []);

        // Once stock has moved, its unit and whether it is counted can't change (the ledger is in that unit).
        if ($existing && DB::table('stock_ledger_entries')->where('item_id', $existing->getKey())->exists()) {
            if ((int) $data['stock_uom_id'] !== (int) $existing->stock_uom_id) {
                $errors['stock_uom_id'] = __('This item already has stock movements in its stock unit, so the stock unit can\'t change. Add the new unit under Other Units instead.');
            }
            if (empty($data['is_stock_item'])) {
                $errors['is_stock_item'] = __('This item already has stock movements, so it must keep stock.');
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Templates list attributes; variants give one allowed value for each, in a combination no sibling has. */
    private function variantErrors(array $data, ?Document $existing): array
    {
        $rows = $data['attributes'] ?? [];
        $template = filled($data['variant_of_id'] ?? null) ? DB::table('items')->find($data['variant_of_id']) : null;

        if (! empty($data['has_variants'])) {
            if ($template) {
                return ['variant_of_id' => __('A template can\'t be a variant of another item.')];
            }
            if (! $rows) {
                return ['attributes' => __('A template needs at least one attribute, for example Colour or Size.')];
            }
            if ($existing && DB::table('stock_ledger_entries')->where('item_id', $existing->getKey())->exists()) {
                return ['has_variants' => __('This item already has stock movements, so it can\'t become a template. Create a new template item instead.')];
            }
            $ids = array_map(fn ($r) => (int) ($r['attribute_id'] ?? 0), $rows);
            if (count($ids) !== count(array_unique($ids))) {
                return ['attributes' => __('An attribute is listed twice.')];
            }
            if ($existing && ($variants = DB::table('items')->where('variant_of_id', $existing->getKey())->pluck('id'))->isNotEmpty()) {
                $used = DB::table('item_variant_attributes')->where('parent_type', 'item')->whereIn('parent_id', $variants)->distinct()->pluck('attribute_id')->map(fn ($id) => (int) $id)->all();
                if (array_diff($used, $ids)) {
                    return ['attributes' => __('Variants use an attribute you removed. Keep it, or remove those variants first.')];
                }
            }

            return [];
        }

        if (! $template) {
            return $rows ? ['attributes' => __('Only templates and their variants have attributes. Tick "Has Variants", or choose the template under "Variant Of".')] : [];
        }
        if (! $template->has_variants) {
            return ['variant_of_id' => __(':item isn\'t a template. Tick "Has Variants" on it first.', ['item' => $template->item_name])];
        }

        $wanted = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $template->id])->pluck('attribute_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $given = collect($rows)->mapWithKeys(fn ($r) => [(int) ($r['attribute_id'] ?? 0) => trim((string) ($r['attribute_value'] ?? ''))]);
        if ($given->keys()->sort()->values()->all() !== $wanted || $given->contains('')) {
            return ['attributes' => __('A variant needs one value for each of the template\'s attributes (:list).', ['list' => DB::table('item_attributes')->whereIn('id', $wanted)->pluck('attribute_name')->join(', ')])];
        }
        foreach ($given as $attribute => $value) {
            $definition = DB::table('item_attributes')->where('id', $attribute)->first(['attribute_name', 'allows_several']);
            // An attribute that allows several (a plan's modules) takes a list separated by commas; others one value.
            $parts = $definition?->allows_several ? array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen')) : [$value];
            foreach ($parts as $part) {
                $exists = DB::table('item_attribute_values')->where(['parent_type' => 'item_attribute', 'parent_id' => $attribute])->whereRaw('lower(attribute_value) = ?', [mb_strtolower($part)])->exists();
                if (! $exists) {
                    return ['attributes' => __('":value" isn\'t a value of :attribute. Add it under Items → Item Attribute first.', ['value' => $part, 'attribute' => $definition?->attribute_name])];
                }
            }
        }

        $key = self::combination($given->all());
        foreach (DB::table('items')->where('variant_of_id', $template->id)->when($existing, fn ($q) => $q->where('id', '<>', $existing->getKey()))->get(['id', 'name']) as $sibling) {
            $theirs = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $sibling->id])->pluck('attribute_value', 'attribute_id')->all();
            if (self::combination($theirs) === $key) {
                return ['attributes' => __('Variant :code already has these values.', ['code' => $sibling->name])];
            }
        }

        return [];
    }

    /**
     * The values as one comparable key; several values of one attribute count in any order.
     *
     * @param  array<int, string>  $values  attribute id => value (or values separated by commas)
     */
    public static function combination(array $values): string
    {
        ksort($values);

        return implode('|', array_map(function ($v) {
            $parts = array_map(fn ($p) => mb_strtolower(trim($p)), explode(',', (string) $v));
            sort($parts);

            return implode(',', $parts);
        }, $values));
    }

    public function actions(): array
    {
        return [new DocumentAction(
            name: 'printLabels',
            label: __('Print labels'),
            icon: 'heroicon-o-qr-code',
            visible: fn (Document $d) => ! $d->has_variants,
            handler: fn (Document $d, User $user, array $data) => Labels::url([[(int) $d->getKey(), (int) ($data['count'] ?? 1)]], $data),
            success: __('The labels open in a new tab.'),
            form: Labels::form(withQuantity: true),
        ), new DocumentAction(
            name: 'createVariants',
            label: __('Create variants'),
            icon: 'heroicon-o-squares-plus',
            // Any item that isn't a variant: the page sets its attributes and makes it a template (an item with stock can't be one).
            visible: fn (Document $d, User $user) => $d->variant_of_id === null && app(Permissions::class)->can($user, DocType::named('item'), PermissionType::Create)
                && ($d->has_variants || ! DB::table('stock_ledger_entries')->where('item_id', $d->getKey())->exists()),
            handler: fn (Document $d) => '/next/items/'.$d->getKey().'/variants',
            navigate: true,
        )];
    }

    /**
     * Every combination of the template's attribute values that has no variant
     * yet, e.g. SHIRT-RED-L "Shirt (Red / L)", copying the template's settings.
     *
     * @return list<Document>
     */
    public function createVariants(Document $template, User $user): array
    {
        $documents = app(DocumentService::class);
        $rows = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $template->getKey()])->orderBy('idx')->get();

        $axes = [];
        foreach ($rows as $row) {
            $all = DB::table('item_attribute_values')->where(['parent_type' => 'item_attribute', 'parent_id' => $row->attribute_id])->orderBy('idx')->get(['attribute_value', 'abbreviation']);
            $only = array_map(fn ($v) => mb_strtolower(trim($v)), array_filter(explode(',', (string) $row->attribute_value), fn ($v) => trim($v) !== ''));
            $axes[(int) $row->attribute_id] = $only ? $all->filter(fn ($v) => in_array(mb_strtolower($v->attribute_value), $only, true))->values()->all() : $all->all();
        }

        $combinations = [[]];
        foreach ($axes as $attribute => $values) {
            $next = [];
            foreach ($combinations as $combo) {
                foreach ($values as $value) {
                    $next[] = $combo + [$attribute => $value];
                }
            }
            $combinations = $next;
        }

        $existing = DB::table('items')->where('variant_of_id', $template->getKey())->pluck('id')
            ->map(fn ($id) => self::combination(DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $id])->pluck('attribute_value', 'attribute_id')->all()))->flip();
        $uoms = $documents->rows($template, 'uoms')->map(fn ($r) => ['uom_id' => $r->uom_id, 'conversion_factor' => (string) $r->conversion_factor])->all();

        $made = [];
        foreach ($combinations as $combo) {
            $values = array_map(fn ($v) => $v->attribute_value, $combo);
            if ($combo === [] || $existing->has(self::combination($values))) {
                continue;
            }
            $made[] = $documents->create(DocType::named('item'), [
                'name' => $template->name.'-'.implode('-', array_map(fn ($v) => $v->abbreviation, $combo)),
                'item_name' => $template->item_name.' ('.implode(' / ', $values).')',
                'variant_of_id' => $template->getKey(),
                'item_group_id' => $template->item_group_id, 'stock_uom_id' => $template->stock_uom_id,
                'is_stock_item' => $template->is_stock_item, 'valuation_method' => $template->valuation_method,
                'has_batch_no' => $template->has_batch_no, 'has_serial_no' => $template->has_serial_no, 'description' => $template->description,
                'uoms' => $uoms,
                'attributes' => collect($combo)->map(fn ($v, $attribute) => ['attribute_id' => $attribute, 'attribute_value' => $v->attribute_value])->values()->all(),
            ], $user);
        }

        return $made;
    }
}
