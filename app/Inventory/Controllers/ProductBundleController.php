<?php

namespace App\Inventory\Controllers;

use App\Documents\DocumentUrls;
use App\Inventory\ItemDeletion;
use App\Inventory\ItemUsage;
use App\Inventory\ItemVariants;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\PriceLookup;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Product bundles (spec §6.2): several items sold as one. The user gives a
 * name, the items and a price; the bundle makes the item it is sold as, which
 * keeps no stock: selling it takes the components that keep stock out of it and
 * costs what they cost (App\Inventory\Bundles); services are just part of it. The name, price and barcode are that item's
 * own, so its page, Item Price, invoices and tills always agree.
 */
class ProductBundleController extends DocumentController
{
    public function prepare(array $data): array
    {
        // An existing item given by the API or an import: the bundle takes its name.
        if (blank($data['id'] ?? null) && is_numeric($data['item_id'] ?? null) && $name = DB::table('items')->where('id', $data['item_id'])->value('item_name')) {
            $data['bundle_name'] = $name;
        }
        $data['separate_price'] = $this->separatePrice($data['items'] ?? []);

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $own = (int) ($data['item_id'] ?? 0);
        $bundle = $own ? DB::table('items')->find($own) : null;
        if ($own && (! $bundle || $bundle->is_stock_item || $bundle->has_variants)) {
            throw ValidationException::withMessages(['item_id' => __('The bundle item must be an item with "Keep Stock" off (the bundle has no stock of its own), and not a template.')]);
        }

        // Also from the other side: an item already inside a bundle can't be sold as one.
        if ($own && DB::table('product_bundle_items')->where(['parent_type' => 'product_bundle', 'item_id' => $own])->exists()) {
            throw ValidationException::withMessages(['item_id' => __(':item is inside another bundle, so it can\'t be a bundle itself.', ['item' => $bundle->item_name])]);
        }

        $errors = [];
        $seen = [];
        $bundles = DB::table('product_bundles')->whereNotNull('item_id')->pluck('item_id')->map(fn ($id) => (int) $id)->all();
        foreach ($data['items'] ?? [] as $i => $row) {
            $n = $i + 1;
            $item = DB::table('items')->find($row['item_id'] ?? null);
            if (! $item) {
                $errors["items.{$i}.item_id"] = __('Row :n: choose an item.', ['n' => $n]);
            } elseif ($item->has_variants) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item has variants. Choose the variant that is in the bundle, e.g. its size or plan.', ['n' => $n, 'item' => $item->item_name]);
            } elseif ((int) $item->id === $own || in_array((int) $item->id, $bundles, true)) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item is a bundle itself. Add the items in it instead.', ['n' => $n, 'item' => $item->item_name]);
            } elseif ($item->has_batch_no || $item->has_serial_no) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item uses batch or serial numbers. A bundle\'s sale can\'t say which of them left, so sell it on its own row instead.', ['n' => $n, 'item' => $item->item_name]);
            } elseif (isset($seen[$item->id])) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item is already in row :first; put its whole quantity on one row.', ['n' => $n, 'item' => $item->item_name, 'first' => $seen[$item->id]]);
            } else {
                $seen[$item->id] = $n;
            }
            if (! Decimal::is($row['qty'] ?? null) || bccomp((string) $row['qty'], '0', 9) <= 0) {
                $errors["items.{$i}.qty"] = __('Row :n: the quantity must be more than 0.', ['n' => $n]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function afterCreate(Document $document, ?User $user): void
    {
        $given = $document->only(['bundle_name', 'price', 'barcode', 'is_enabled']);
        if ($document->item_id === null) {
            $item = $this->makeItem($document, $user);
            $document->forceFill(['item_id' => $item->getKey(), 'owns_item' => true])->save();
            $before = ['bundle_name' => $given['bundle_name'], 'is_enabled' => true, 'price' => null, 'barcode' => null];
        } else {
            $before = ['is_enabled' => $given['is_enabled']] + $this->liveValues($document);
            // Not given: the item keeps the ones it has.
            $given = array_merge($given, array_filter(['price' => $given['price'] ?? $before['price'], 'barcode' => $given['barcode'] ?? $before['barcode']], fn ($v) => $v !== null));
        }
        $this->follow($document, $before, $given, $user);
    }

    public function afterChange(Document $document, array $before, ?User $user): void
    {
        $this->follow($document, $before, $document->only(['bundle_name', 'price', 'barcode', 'is_enabled']), $user);
    }

    public function liveValues(Document $document): array
    {
        $item = $document->item_id ? $this->item($document) : null;
        if (! $item) {
            return [];
        }
        $rows = DB::table('product_bundle_items')->where(['parent_type' => 'product_bundle', 'parent_id' => $document->getKey()])->orderBy('idx')->get(['item_id', 'qty']);
        $price = ItemVariants::inUse($item, $this->priceList(), 0);

        return ['bundle_name' => $item->item_name, 'price' => $price ? (string) $price->price_list_rate : null,
            'separate_price' => $this->separatePrice($rows->map(fn ($r) => (array) $r)->all()), 'barcode' => $this->mainBarcode($item)?->barcode];
    }

    public function optionFields(): array
    {
        return ['items.item_id'];
    }

    /** What can be in a bundle: goods and services, but no other bundle, and nothing already in this one. */
    public function fieldOptions(string $field, string $search, array $row, array $values, array $taken, User $user): array
    {
        $filters = DocType::named('product_bundle_item')->field('item_id')->resolvedLinkFilters(fn () => null);
        $except = [...DB::table('product_bundles')->whereNotNull('item_id')->pluck('item_id')->all(), ...array_filter($taken, 'is_numeric')];

        return ['options' => collect(app(LinkOptions::class)->search('item', $search, $filters, $except))->map(fn (string $label, int $id) => ['value' => (string) $id, 'label' => $label])->values()->all()];
    }

    public function hiddenFor(User $user): array
    {
        return app(Permissions::class)->can($user, DocType::named('item_price'), PermissionType::Read) ? [] : ['price', 'separate_price'];
    }

    /** A bundle that was sold stays: its history needs it. Otherwise the item Zanix made for it goes too, with its prices. */
    public function beforeDelete(Document $document, ?User $user): void
    {
        if (! $document->owns_item || ! ($item = $this->item($document))) {
            return;
        }
        if ($why = $this->used($document)) {
            throw ValidationException::withMessages(['id' => __(':item can\'t be deleted.', ['item' => $item->item_name]).' '.$why.' '
                .__('Disable it instead: it stays in your history, and new documents no longer offer it.')]);
        }
        DB::table('product_bundles')->where('id', $document->getKey())->update(['item_id' => null]);
        app(DocumentService::class)->delete($item, $this->actor($user, PermissionType::Delete));
    }

    public function deleteDialog(Document $document, User $user): array
    {
        if (! $document->owns_item) {
            return [];
        }
        if (! ($why = $this->used($document))) {
            return ['detail' => __('Its price is deleted with it. The items in it stay.')];
        }
        $canDisable = $document->is_enabled && app(Permissions::class)->can($user, $document->docType(), PermissionType::Write);

        return ['confirm' => __(':item can\'t be deleted', ['item' => $document->bundle_name]), 'blocked' => true]
            + ($canDisable
                ? ['detail' => $why.' '.__('Disable it instead: it stays in your history, and new documents no longer offer it.'), 'yes' => __('Disable'), 'action' => 'disable']
                : ['detail' => $why]);
    }

    public function actions(): array
    {
        return [new DocumentAction(
            name: 'openItem',
            label: __('Image, taxes and more'),
            icon: 'heroicon-o-cube',
            visible: fn (Document $d, User $user) => $d->item_id !== null && app(Permissions::class)->canSee($user, DocType::named('item'), (int) $d->item_id),
            handler: fn (Document $d) => DocumentUrls::edit('item', $d->item_id),
            navigate: true,
        ), new DocumentAction(
            // Offered by the delete question when the bundle was sold.
            name: 'disable',
            label: __('Disable'),
            icon: 'heroicon-o-no-symbol',
            visible: fn (Document $d, User $user) => $d->is_enabled && app(Permissions::class)->can($user, $d->docType(), PermissionType::Write),
            handler: fn (Document $d, User $user) => app(DocumentService::class)->update($d, ['is_enabled' => false], $user),
            success: __('Disabled. New documents no longer offer it.'),
            hidden: true,
        )];
    }

    /** Puts what changed on the form on the bundle's item: its name, whether it is offered, its barcode and its price. */
    private function follow(Document $document, array $before, array $after, ?User $user): void
    {
        DB::table('product_bundles')->where('id', $document->getKey())->update(['price' => null, 'separate_price' => null, 'barcode' => null]);
        if (! ($item = $this->item($document))) {
            return;
        }

        $changes = [];
        if ($after['bundle_name'] !== $before['bundle_name']) {
            $changes['item_name'] = $after['bundle_name'];
        }
        if ((bool) $after['is_enabled'] !== (bool) $before['is_enabled']) {
            $changes['is_enabled'] = (bool) $after['is_enabled'];
        }
        $barcode = trim((string) $after['barcode']);
        if ($barcode !== (string) $before['barcode']) {
            $main = $this->mainBarcode($item);
            $rows = app(DocumentService::class)->rows($item, 'barcodes')->map(fn (Document $r) => $r->only(['id', 'barcode', 'uom_id', 'barcode_type']));
            $rows = $main ? $rows->map(fn (array $r) => (int) $r['id'] === (int) $main->id ? ['barcode' => $barcode] + $r : $r) : $rows->prepend(['barcode' => $barcode]);
            $changes['barcodes'] = $rows->filter(fn (array $r) => filled($r['barcode']))->values()->all();
        }
        if ($changes) {
            $this->attempt(fn () => app(DocumentService::class)->update($item, $changes, $this->actor($user, PermissionType::Write)));
        }

        $this->savePrice($item, $before['price'], $after['price'], $user);
    }

    /** The bundle's price is an ordinary item price: changed, added or taken off, with the user's own access to prices. */
    private function savePrice(Document $item, mixed $before, mixed $after, ?User $user): void
    {
        $same = $before === null || $after === null ? $before === $after : bccomp((string) $before, (string) $after, 3) === 0;
        if ($same || ($user && in_array('price', $this->hiddenFor($user), true))) {
            return;
        }
        $documents = app(DocumentService::class);
        if (! ($list = $this->priceList())) {
            throw ValidationException::withMessages(['price' => __('There is no selling price list in use. Add one under Items → Price List first, or leave the price empty.')]);
        }
        $price = ItemVariants::inUse($item, $list, 0);
        $this->attempt(fn () => match (true) {
            $after === null => $price && $documents->delete($price, $user),
            $price !== null => $documents->update($price, ['price_list_rate' => (string) $after], $user),
            default => $documents->create(DocType::named('item_price'), ['item_id' => $item->getKey(), 'price_list_id' => $list, 'price_list_rate' => (string) $after], $user),
        }, 'price');
    }

    /** The item the bundle is sold as, in the group of the first item in it. */
    private function makeItem(Document $document, ?User $user): Document
    {
        $first = DB::table('items')->find(DB::table('product_bundle_items')->where(['parent_type' => 'product_bundle', 'parent_id' => $document->getKey()])->orderBy('idx')->value('item_id'));
        $unit = DB::table('uoms')->where('is_enabled', true)->whereRaw("lower(uom_name) in ('set', 'piece')")->orderByRaw("lower(uom_name) = 'set' desc")->value('id');

        return $this->attempt(fn () => app(DocumentService::class)->create(DocType::named('item'), [
            'name' => $this->code($document->bundle_name), 'item_name' => $document->bundle_name, 'item_group_id' => $first->item_group_id,
            'stock_uom_id' => $unit ?? $first->stock_uom_id, 'is_stock_item' => false, 'is_enabled' => true,
        ], $this->actor($user, PermissionType::Create)));
    }

    /** SUMMER-SET, or SUMMER-SET-2 when an item has that code already. */
    private function code(string $name): string
    {
        $code = mb_substr(mb_strtoupper(trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', $name) ?? '', '-')), 0, 130) ?: 'BUNDLE';
        for ($n = 1, $try = $code; DB::table('items')->whereRaw('lower(name) = lower(?)', [$try])->exists(); $try = $code.'-'.++$n);

        return $try;
    }

    /** What the items cost one by one today; null while one has no price. */
    private function separatePrice(array $rows): ?string
    {
        $list = $this->priceList();
        $total = '0';
        $priced = false;
        foreach ($rows as $row) {
            $row = (array) $row;
            if (blank($row['item_id'] ?? null)) {
                continue;
            }
            if (! $list || ! is_numeric($row['item_id']) || ! Decimal::is($row['qty'] ?? null) || ! ($price = app(PriceLookup::class)->rate((int) $row['item_id'], $list, null, now()->toDateString()))) {
                return null;
            }
            $total = bcadd($total, bcmul($price['rate'], (string) $row['qty'], 9), 9);
            $priced = true;
        }

        return $priced ? bcadd($total, '0.0005', 3) : null;
    }

    /** The one sales use when a customer has none of their own (TransactionController). */
    private function priceList(): int
    {
        return (int) DB::table('price_lists')->where(['selling' => true, 'is_enabled' => true])->orderBy('id')->value('id');
    }

    private function item(Document $bundle): ?Document
    {
        return Document::for(DocType::named('item'))->newQuery()->find($bundle->item_id);
    }

    private function mainBarcode(Document $item): ?object
    {
        return DB::table('item_barcodes')->where(['parent_type' => 'item', 'parent_id' => $item->getKey()])->whereNull('uom_id')->orderBy('idx')->first(['id', 'barcode']);
    }

    /** Where the bundle was used, as a sentence; its own record doesn't count. */
    private function used(Document $document): ?string
    {
        $uses = app(ItemUsage::class)->of([(int) $document->item_id])[(int) $document->item_id] ?? [];
        unset($uses[$document->docType()->displayLabel()]);

        return $uses ? ItemDeletion::reason($uses) : null;
    }

    /** The bundle's item belongs to the bundle: who may change bundles needs no access to items for it. */
    private function actor(?User $user, PermissionType $permission): ?User
    {
        return $user && app(Permissions::class)->can($user, DocType::named('item'), $permission) ? $user : null;
    }

    /** Runs a save of the item or its price, with its messages on the bundle's own fields. */
    private function attempt(callable $save, ?string $field = null): mixed
    {
        try {
            return $save();
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $messages, string $key) => [
                $field ?? (str_starts_with($key, 'barcodes') ? 'barcode' : 'bundle_name') => preg_replace('/^[^:]{1,20}\d+:\s*/u', '', $messages[0]) ?? $messages[0],
            ])->all());
        }
    }
}
