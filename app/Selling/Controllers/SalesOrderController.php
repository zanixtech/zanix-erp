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
 * Sales Order (spec §6.3): what the customer ordered; delivery notes and
 * invoices are made from it, and it shows how much is delivered and billed
 * ("half delivered, not yet invoiced"). It posts nothing itself.
 */
class SalesOrderController extends TransactionController
{
    protected function kind(): string
    {
        return 'sales';
    }

    protected function partyField(): string
    {
        return 'customer_id';
    }

    protected function partyType(): string
    {
        return 'customer';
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
        return SellingChain::linkErrors($data, ['quotation_detail_id' => ['quotation_items', 'quotations']]);
    }

    public function onSubmit(Document $document): void
    {
        app(SellingChain::class)->refresh('sales_order', $document->getKey());
        $this->quotations($document);
    }

    public function beforeCancel(Document $document): void
    {
        $rows = DB::table('sales_order_items')->where(['parent_type' => 'sales_order', 'parent_id' => $document->getKey()])->pluck('id');
        $after = DB::table('delivery_note_items')->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.parent_id')->whereIn('so_detail_id', $rows)->where('delivery_notes.docstatus', 1)->pluck('delivery_notes.name')
            ->merge(DB::table('sales_invoice_items')->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.parent_id')->whereIn('so_detail_id', $rows)->where('sales_invoices.docstatus', 1)->pluck('sales_invoices.name'))->unique();
        if ($after->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('This order was already delivered or billed (:names). Cancel those first.', ['names' => $after->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        DB::table('sales_orders')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
        $this->quotations($document);
    }

    private function quotations(Document $order): void
    {
        $lines = DB::table('sales_order_items')->where(['parent_type' => 'sales_order', 'parent_id' => $order->getKey()])->whereNotNull('quotation_detail_id')->pluck('quotation_detail_id');
        DB::table('quotation_items')->whereIn('id', $lines)->distinct()->pluck('parent_id')->each(fn ($id) => app(SellingChain::class)->refresh('quotation', (int) $id));
    }

    public function actions(): array
    {
        $can = fn (string $type, User $user) => app(Permissions::class)->can($user, DocType::named($type), PermissionType::Create);
        $active = fn (Document $d) => $d->docstatus === DocStatus::Submitted && $d->status !== 'Completed';

        return [
            new DocumentAction('makeDeliveryNote', __('Make Delivery Note'), 'heroicon-o-truck',
                fn (Document $d, User $u) => $active($d) && in_array($d->status, ['To Deliver and Bill', 'To Deliver'], true) && $can('delivery_note', $u),
                fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'delivery_note', $u, fn ($r) => SellingChain::left($r, 'delivered_qty')),
                __('Delivery note created as a draft.')),
            new DocumentAction('makeInvoice', __('Make Invoice'), 'heroicon-o-document-currency-dollar',
                fn (Document $d, User $u) => $active($d) && in_array($d->status, ['To Deliver and Bill', 'To Bill'], true) && $can('sales_invoice', $u),
                fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'sales_invoice', $u, fn ($r) => SellingChain::left($r, 'billed_qty'),
                    ['update_stock' => ! SellingChain::company($d)->uses_delivery_notes]),
                __('Invoice created as a draft.')),
        ];
    }
}
