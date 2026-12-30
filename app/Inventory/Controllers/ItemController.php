<?php

namespace App\Inventory\Controllers;

use App\Accounting\Taxes\TaxAccounts;
use App\Inventory\ItemDeletion;
use App\Inventory\ItemUsage;
use App\Inventory\Labels;
use App\Inventory\VariantUnits;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Metadata\FormAction;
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
    public function prepare(array $data): array
    {
        $stock = (int) ($data['stock_uom_id'] ?? 0);
        foreach ($data['barcodes'] ?? [] as $i => $row) {
            if (filled($row['uom_id'] ?? null) && (int) $row['uom_id'] === $stock) {
                $data['barcodes'][$i]['uom_id'] = null; // the stock unit is the empty one
            }
        }
        // A new variant starts with its main item's units.
        if (blank($data['id'] ?? null) && filled($data['variant_of_id'] ?? null) && is_numeric($data['variant_of_id'])) {
            $data['uoms'] = VariantUnits::withMainItems(array_values($data['uoms'] ?? []), (int) $data['variant_of_id'], $stock);
        }

        return $data;
    }

    public function afterChange(Document $document, array $before, ?User $user): void
    {
        // The item a bundle is sold as, renamed on its own page: the bundles list follows.
        DB::table('product_bundles')->where('item_id', $document->getKey())->update(['bundle_name' => $document->item_name]);
        if ($document->has_variants) {
            app(VariantUnits::class)->follow($document, $before['uoms'] ?? [], $user);
        }
    }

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

        foreach ($data['barcodes'] ?? [] as $i => $row) {
            if (filled($row['uom_id'] ?? null) && ! isset($units[(int) $row['uom_id']])) {
                $errors["barcodes.{$i}.uom_id"] = __('Row :n: this item has no :unit under Other Units. Add it there first, or leave the unit empty.', ['n' => $i + 1, 'unit' => DB::table('uoms')->where('id', $row['uom_id'])->value('uom_name')]);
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

        // Turning it into a normal item or a variant would leave its own variants without a main item.
        if ($existing && ($count = DB::table('items')->where('variant_of_id', $existing->getKey())->count()) > 0) {
            return ['has_variants' => trans_choice('This item has :count variant, so it must stay an item with variants. Delete the variant first.|This item has :count variants, so it must stay an item with variants. Delete the variants first.', $count)];
        }

        if (! $template) {
            return $rows ? ['attributes' => __('Only templates and their variants have attributes. Tick "Has Variants", or choose the template under "Variant Of".')] : [];
        }
        if (! $template->has_variants) {
            return ['variant_of_id' => __(':item isn\'t a template. Tick "Has Variants" on it first.', ['item' => $template->item_name])];
        }

        $wanted = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $template->id])->pluck('attribute_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($wanted === []) {
            return ['variant_of_id' => __(':item has no attributes yet. Open it and click "Create variants" to choose them, e.g. Size and Color.', ['item' => $template->item_name])];
        }
        $given = collect($rows)->mapWithKeys(fn ($r) => [(int) ($r['attribute_id'] ?? 0) => trim((string) ($r['attribute_value'] ?? ''))]);
        // A change to something else (disabling it, its price or barcode) doesn't ask for an attribute the main item got later.
        if ($existing && (int) $existing->variant_of_id === (int) $template->id
            && $given->sortKeys()->all() === DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $existing->getKey()])
                ->pluck('attribute_value', 'attribute_id')->map(fn ($v) => trim((string) $v))->sortKeys()->all()) {
            return [];
        }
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

    /** No variants, has variants, or a variant of another item: one question instead of three fields (Aga, 2026-12-27). */
    public function formChoices(): array
    {
        return ['has_variants' => ['label' => __('Variants'), 'options' => [
            ['value' => 'none', 'label' => __('No variants'), 'help' => __('One item, sold as it is.'),
                'when' => [], 'sets' => ['has_variants' => false, 'variant_of_id' => null, 'attributes' => []]],
            ['value' => 'template', 'label' => __('Has variants'), 'help' => __('Comes in versions, e.g. sizes and colors. After saving, you choose the attributes and add the variants.'),
                'when' => ['has_variants' => true], 'sets' => ['has_variants' => true, 'variant_of_id' => null, 'attributes' => []]],
            ['value' => 'variant', 'label' => __('Is a variant of another item'), 'help' => __('One version of an item, e.g. T-shirt-XL-Red of T-shirt.'),
                'when' => ['variant_of_id' => true], 'sets' => ['has_variants' => false, 'attributes' => []], 'shows' => ['variant_of_id', 'attributes'], 'needs' => 'variant_of_id', 'missing' => __('Choose the main item, e.g. T-shirt.')],
        ]]];
    }

    public function inlineTables(): array
    {
        return ['uoms'];
    }

    /** A new item with variants goes on to its variants page, where they are made. */
    public function openAfterCreate(Document $document, User $user): ?string
    {
        return $document->has_variants && app(Permissions::class)->can($user, DocType::named('item'), PermissionType::Write)
            ? '/next/items/'.$document->getKey().'/variants' : null;
    }

    /** Choosing the main item lists its attributes, keeping the values already chosen for the same ones. */
    public function tableActions(): array
    {
        return ['attributes' => [new FormAction('fromTemplate', '', function (array $values) {
            $given = collect($values['attributes'] ?? [])->mapWithKeys(fn ($r) => [(int) ($r['attribute_id'] ?? 0) => (array) $r]);
            $template = filled($values['variant_of_id'] ?? null) ? DB::table('items')->find($values['variant_of_id']) : null;
            $ids = $template ? DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $template->id])->orderBy('idx')->pluck('attribute_id') : collect();

            return ['values' => ['attributes' => $ids->map(fn ($id) => ['id' => $given[(int) $id]['id'] ?? null, 'attribute_id' => (int) $id, 'attribute_value' => $given[(int) $id]['attribute_value'] ?? null])->all()],
                'message' => $template && $ids->isEmpty() ? __(':item has no attributes yet. Open it and click "Create variants" to choose them, e.g. Size and Color.', ['item' => $template->item_name]) : null];
        }, onChange: 'variant_of_id', fixed: ['attribute_id'])]];
    }

    public function optionFields(): array
    {
        return ['attributes.attribute_value'];
    }

    /** The attribute's own values. Where it allows several, each choice adds a value to the ones chosen or takes it off. */
    public function fieldOptions(string $field, string $search, array $row, array $values, array $taken, User $user): array
    {
        $attribute = DB::table('item_attributes')->find($row['attribute_id'] ?? null);
        if (! $attribute) {
            return ['options' => [], 'empty' => __('Choose the main item first.')];
        }
        $all = DB::table('item_attribute_values')->where(['parent_type' => 'item_attribute', 'parent_id' => $attribute->id])->orderBy('idx')->pluck('attribute_value');
        $found = $all->filter(fn (string $v) => $search === '' || mb_stripos($v, $search) !== false);
        $empty = $all->isEmpty() ? __('This attribute has no values yet. Add them under Items → Item Attribute.') : null;
        if (! $attribute->allows_several) {
            return ['options' => $found->map(fn (string $v) => ['value' => $v, 'label' => $v])->values()->all(), 'empty' => $empty];
        }

        $same = fn (string $a) => fn (string $b) => mb_strtolower($a) === mb_strtolower($b);
        $chosen = collect(explode(',', (string) ($row['attribute_value'] ?? '')))->map(fn ($v) => trim($v))->filter()->values();

        return ['empty' => $empty, 'options' => $found->map(function (string $v) use ($all, $chosen, $same) {
            $on = $chosen->contains($same($v));
            // Kept in the attribute's own order, as on the variants page.
            $list = $all->filter(fn (string $o) => $same($o)($v) ? ! $on : $chosen->contains($same($o)))->implode(', ');

            return ['value' => $list, 'display' => $list, 'label' => $on ? __('Remove :value', ['value' => $v]) : __('Add :value', ['value' => $v])];
        })->values()->all()];
    }

    /** An item in use stays: its history needs it. Its prices go with it. */
    public function beforeDelete(Document $document, ?User $user): void
    {
        $variants = DB::table('items')->where('variant_of_id', $document->getKey())->count();
        if ($variants > 0) {
            throw ValidationException::withMessages(['id' => trans_choice(':item has :count variant. Delete it first.|:item has :count variants. Delete them first.', $variants, ['item' => $document->item_name])]);
        }
        if ($uses = app(ItemUsage::class)->of([(int) $document->getKey()])) {
            throw ValidationException::withMessages(['id' => __(':item can\'t be deleted.', ['item' => $document->item_name]).' '.ItemDeletion::reason($uses[(int) $document->getKey()]).' '
                .__('Disable it instead: it stays in your history, and new documents no longer offer it.')]);
        }

        // Through the service, so each price's deletion is recorded; no permission of its own, it belongs to the item.
        foreach (Document::for(DocType::named('item_price'))->newQuery()->where('item_id', $document->getKey())->get() as $price) {
            app(DocumentService::class)->delete($price);
        }
    }

    public function deleteDialog(Document $document, User $user): array
    {
        return app(ItemDeletion::class)->dialog($document, $user);
    }

    public function deleteFromForm(Document $document, User $user): void
    {
        app(ItemDeletion::class)->delete($document, $user);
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
        ), new DocumentAction(
            name: 'allVariants',
            label: __('Variants and prices'),
            icon: 'heroicon-o-squares-plus',
            visible: fn (Document $d, User $user) => $d->variant_of_id !== null && app(Permissions::class)->can($user, DocType::named('item'), PermissionType::Create)
                && app(Permissions::class)->can($user, DocType::named('item'), PermissionType::Write),
            handler: fn (Document $d) => '/next/items/'.$d->variant_of_id.'/variants',
            navigate: true,
        ), new DocumentAction(
            // Offered by the delete question when the item is used (ItemDeletion::dialog).
            name: 'disable',
            label: __('Disable'),
            icon: 'heroicon-o-no-symbol',
            visible: fn (Document $d, User $user) => app(Permissions::class)->can($user, DocType::named('item'), PermissionType::Write)
                && ($d->is_enabled || DB::table('items')->where(['variant_of_id' => $d->getKey(), 'is_enabled' => true])->exists()),
            handler: fn (Document $d, User $user) => app(ItemDeletion::class)->disable($d, $user),
            success: __('Disabled. New documents no longer offer it.'),
            hidden: true,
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
