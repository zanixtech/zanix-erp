<?php

namespace App\Http\Controllers\Next;

use App\Documents\DocumentUrls;
use App\Inventory\ItemDeletion;
use App\Inventory\ItemVariants;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Notices\Notice;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** An item's variants page (App\Inventory\ItemVariants): its attributes and one row per new variant. */
final class ItemVariantsController
{
    public function __construct(private readonly ItemVariants $variants) {}

    public function show(Request $request, string $subdomain, int $id): Response
    {
        [$item, $user] = $this->open($request, $id);
        $seesPrices = app(Permissions::class)->can($user, DocType::named('item_price'), PermissionType::Read);

        return Inertia::render('Items/Variants', [
            'item' => ['id' => (int) $item->getKey(), 'code' => $item->name, 'name' => $item->item_name, 'url' => DocumentUrls::edit('item', $item->getKey())],
            'saveUrl' => '/next/items/'.$item->getKey().'/variants',
            'canDelete' => app(Permissions::class)->can($user, DocType::named('item'), PermissionType::Delete),
            'seesPrices' => $seesPrices,
            // On new variants' rows.
            'canAddPrices' => app(Permissions::class)->can($user, DocType::named('item_price'), PermissionType::Create),
            'canPrice' => $seesPrices && app(Permissions::class)->can($user, DocType::named('item_price'), PermissionType::Create) && app(Permissions::class)->can($user, DocType::named('item_price'), PermissionType::Write),
            'canUnprice' => app(Permissions::class)->can($user, DocType::named('item_price'), PermissionType::Delete),
            'newAttributeUrl' => DocumentUrls::create('item_attribute'),
        ] + $this->variants->page($item, $seesPrices));
    }

    public function store(Request $request, string $subdomain, int $id): RedirectResponse
    {
        [$item, $user] = $this->open($request, $id);
        $rows = array_values(array_filter((array) $request->input('rows', []), 'is_array'));
        if (collect($rows)->contains(fn ($r) => collect((array) ($r['prices'] ?? []))->contains(fn ($p) => filled($p['price_list_id'] ?? null) || filled($p['rate'] ?? null)))) {
            $this->authorize($user, 'item_price', PermissionType::Create);
        }

        $made = $this->variants->save($item, array_map('intval', (array) $request->input('attributes', [])), $rows, $user);
        Notice::success(trans_choice(':count variant made.|:count variants made.', $made))->send();

        return redirect()->to('/next/items/'.$item->getKey().'/variants');
    }

    /** One price for the variants shown on the page. */
    public function price(Request $request, string $subdomain, int $id): RedirectResponse
    {
        [$item, $user] = $this->open($request, $id);
        $this->authorize($user, 'item_price', PermissionType::Create);
        $this->authorize($user, 'item_price', PermissionType::Write);
        $set = $this->variants->price($item, array_map('intval', (array) $request->input('variants', [])), $request->only(['price_list_id', 'uom_id', 'rate']), $user);
        Notice::success(trans_choice('Price set on :count variant.|Price set on :count variants.', $set))->send();

        return redirect()->to('/next/items/'.$item->getKey().'/variants');
    }

    /** One variant's own prices, edited on its row. */
    public function prices(Request $request, string $subdomain, int $id, int $variant): RedirectResponse
    {
        [$item, $user] = $this->open($request, $id);
        $document = Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $item->getKey())->findOrFail($variant);
        $removed = array_map('intval', (array) $request->input('removed', []));
        $this->authorize($user, 'item_price', PermissionType::Create);
        $this->authorize($user, 'item_price', PermissionType::Write);
        if ($removed) {
            $this->authorize($user, 'item_price', PermissionType::Delete);
        }
        $this->variants->savePrices($document, array_values(array_filter((array) $request->input('prices', []), 'is_array')), $removed, $user);
        Notice::success(__('Prices of :item saved.', ['item' => $document->item_name]))->send();

        return redirect()->to('/next/items/'.$item->getKey().'/variants');
    }

    /** Deletes one variant, with its prices. */
    public function destroy(Request $request, string $subdomain, int $id, int $variant, ItemDeletion $deletion): RedirectResponse
    {
        return $this->change($request, $id, $variant, fn (Document $v, User $user) => $deletion->delete($v, $user), __('Deleted.'));
    }

    /** Turns a variant that is used, and so can't be deleted, off. */
    public function disable(Request $request, string $subdomain, int $id, int $variant, ItemDeletion $deletion): RedirectResponse
    {
        return $this->change($request, $id, $variant, fn (Document $v, User $user) => $deletion->disable($v, $user), __('Disabled. New documents no longer offer it.'));
    }

    private function change(Request $request, int $id, int $variant, callable $do, string $done): RedirectResponse
    {
        [$item, $user] = $this->open($request, $id);
        $document = Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $item->getKey())->findOrFail($variant);
        try {
            $do($document, $user);
            Notice::success($done)->send();
        } catch (ValidationException $e) {
            Notice::danger((string) collect($e->errors())->flatten()->first())->persistent()->send();
        } catch (PermissionDenied $e) {
            Notice::danger($e->getMessage())->persistent()->send();
        }

        return redirect()->to('/next/items/'.$item->getKey().'/variants');
    }

    /** @return array{0: Document, 1: User} the template item, for a user who may make items and change it */
    private function open(Request $request, int $id): array
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorize($user, 'item', PermissionType::Write);
        $this->authorize($user, 'item', PermissionType::Create);
        $item = Document::for(DocType::named('item'))->newQuery()->findOrFail($id);
        abort_if($item->variant_of_id !== null, 404);
        abort_unless(app(Permissions::class)->canSee($user, DocType::named('item'), (int) $item->getKey()), 404);

        return [$item, $user];
    }

    private function authorize(User $user, string $docType, PermissionType $type): void
    {
        try {
            app(Permissions::class)->authorize($user, DocType::named($docType), $type);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }
    }
}
