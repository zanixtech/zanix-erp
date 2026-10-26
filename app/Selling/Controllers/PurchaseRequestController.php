<?php

namespace App\Selling\Controllers;

use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\SellingChain;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Purchase Request (spec §6.3): what is needed, before anyone chooses a supplier or a price. */
class PurchaseRequestController extends DocumentController
{
    public function prepare(array $data): array
    {
        $items = DB::table('items')->whereIn('id', array_filter(array_column($data['items'] ?? [], 'item_id')))->get()->keyBy('id');
        foreach ($data['items'] ?? [] as $i => $row) {
            $item = $items->get($row['item_id'] ?? null);
            $data['items'][$i]['item_name'] = $item?->item_name;
            $data['items'][$i]['uom_id'] = ($row['uom_id'] ?? null) ?: $item?->stock_uom_id;
            $data['items'][$i]['warehouse_id'] = ($row['warehouse_id'] ?? null) ?: ($data['set_warehouse_id'] ?? null);
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        foreach ($data['items'] ?? [] as $i => $row) {
            if (! is_numeric($row['qty'] ?? null) || bccomp((string) $row['qty'], '0', 6) <= 0) {
                $errors["items.{$i}.qty"] = __('Row :n: the quantity must be more than 0.', ['n' => $i + 1]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function onSubmit(Document $document): void
    {
        app(SellingChain::class)->refresh('purchase_request', $document->getKey());
    }

    public function onCancel(Document $document): void
    {
        DB::table('purchase_requests')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        return [new DocumentAction('makePurchaseOrder', __('Make Purchase Order'), 'heroicon-o-clipboard-document-check',
            fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && $d->status !== 'Ordered'
                && app(Permissions::class)->can($u, DocType::named('purchase_order'), PermissionType::Create),
            fn (Document $d, User $u, array $data) => app(SellingChain::class)->make($d, 'purchase_order', $u,
                fn ($r) => SellingChain::left($r, 'ordered_qty'), ['supplier_id' => $data['supplier_id']]),
            __('Purchase order created as a draft. Check the prices, then submit it.'),
            form: [Select::make('supplier_id')->label(__('Supplier'))->required()->searchable()
                ->getSearchResultsUsing(fn (?string $search) => app(LinkOptions::class)->search('supplier', $search))
                ->getOptionLabelUsing(fn ($value) => app(LinkOptions::class)->label('supplier', $value))],
        )];
    }
}
