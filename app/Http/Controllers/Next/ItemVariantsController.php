<?php

namespace App\Http\Controllers\Next;

use App\Documents\DocumentUrls;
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
use Inertia\Inertia;
use Inertia\Response;

/** An item's variants page (App\Inventory\ItemVariants): its attributes and one row per new variant. */
final class ItemVariantsController
{
    public function __construct(private readonly ItemVariants $variants) {}

    public function show(Request $request, string $subdomain, int $id): Response
    {
        [$item] = $this->open($request, $id);

        return Inertia::render('Items/Variants', [
            'item' => ['id' => (int) $item->getKey(), 'code' => $item->name, 'name' => $item->item_name, 'url' => DocumentUrls::edit('item', $item->getKey())],
            'saveUrl' => '/next/items/'.$item->getKey().'/variants',
            'newAttributeUrl' => DocumentUrls::create('item_attribute'),
        ] + $this->variants->page($item));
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
