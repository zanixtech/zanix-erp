<?php

namespace App\Selling\Controllers;

use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase Order (spec §6.3): what was ordered from a supplier; receipts and
 * invoices are made from it, and it shows how much was received and billed.
 */
class PurchaseOrderController extends TransactionController
{
    protected function kind(): string
    {
        return 'purchase';
    }

    protected function partyField(): string
    {
        return 'supplier_id';
    }

    protected function partyType(): string
    {
        return 'supplier';
    }

    public function prepare(array $data): array
    {
        $data = $this->prepareLines($data);
        foreach ($data['items'] ?? [] as $i => $row) {
            $data['items'][$i]['warehouse_id'] = ($row['warehouse_id'] ?? null) ?: ($data['set_warehouse_id'] ?? null);
        }

        return $data;
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        return SellingChain::linkErrors($data, ['mr_detail_id' => ['purchase_request_items', 'purchase_requests']]);
    }

    public function onSubmit(Document $document): void
    {
        app(SellingChain::class)->apply($document, 1, ['mr_detail_id' => ['purchase_request_items', 'ordered_qty', 'purchase_request']]);
        app(SellingChain::class)->refresh('purchase_order', $document->getKey());
    }

    public function beforeCancel(Document $document): void
    {
        $rows = DB::table('purchase_order_items')->where(['parent_type' => 'purchase_order', 'parent_id' => $document->getKey()])->pluck('id');
        $after = DB::table('purchase_receipt_items')->join('purchase_receipts', 'purchase_receipts.id', '=', 'purchase_receipt_items.parent_id')->whereIn('po_detail_id', $rows)->where('purchase_receipts.docstatus', 1)->pluck('purchase_receipts.name')
            ->merge(DB::table('purchase_invoice_items')->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_invoice_items.parent_id')->whereIn('po_detail_id', $rows)->where('purchase_invoices.docstatus', 1)->pluck('purchase_invoices.name'))->unique();
        if ($after->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('This order was already received or billed (:names). Cancel those first.', ['names' => $after->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        app(SellingChain::class)->apply($document, -1, ['mr_detail_id' => ['purchase_request_items', 'ordered_qty', 'purchase_request']]);
        DB::table('purchase_orders')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        $can = fn (string $type, User $user) => app(Permissions::class)->can($user, DocType::named($type), PermissionType::Create);
        $active = fn (Document $d) => $d->docstatus === DocStatus::Submitted && $d->status !== 'Completed';

        return [
            new DocumentAction('makePurchaseReceipt', __('Make Purchase Receipt'), 'heroicon-o-inbox-arrow-down',
                fn (Document $d, User $u) => $active($d) && in_array($d->status, ['To Receive and Bill', 'To Receive'], true) && $can('purchase_receipt', $u),
                fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'purchase_receipt', $u, fn ($r) => SellingChain::left($r, 'received_qty')),
                __('Purchase receipt created as a draft.')),
            new DocumentAction('makeInvoice', __('Make Purchase Invoice'), 'heroicon-o-document-currency-dollar',
                fn (Document $d, User $u) => $active($d) && in_array($d->status, ['To Receive and Bill', 'To Bill'], true) && $can('purchase_invoice', $u),
                fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'purchase_invoice', $u, fn ($r) => SellingChain::left($r, 'billed_qty'),
                    ['update_stock' => ! SellingChain::company($d)->uses_purchase_receipts]),
                __('Purchase invoice created as a draft.')),
        ];
    }
}
