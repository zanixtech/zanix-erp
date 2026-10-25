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

/** Quotation (spec §6.3): an offer to a customer; becomes an order or, for a contractor, straight an invoice. */
class QuotationController extends TransactionController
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

    public function onSubmit(Document $document): void
    {
        DB::table('quotations')->where('id', $document->getKey())->update(['status' => 'Open']);
    }

    public function onCancel(Document $document): void
    {
        DB::table('quotations')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        $can = fn (string $type, User $user) => app(Permissions::class)->can($user, DocType::named($type), PermissionType::Create);
        $open = fn (Document $d) => $d->docstatus === DocStatus::Submitted && $d->status === 'Open';

        return [
            new DocumentAction('makeSalesOrder', __('Make Sales Order'), 'heroicon-o-clipboard-document-check',
                fn (Document $d, User $u) => $open($d) && $can('sales_order', $u),
                fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'sales_order', $u, fn ($r) => (string) $r->qty),
                __('Sales order created as a draft.')),
            new DocumentAction('makeInvoice', __('Make Invoice'), 'heroicon-o-document-currency-dollar',
                fn (Document $d, User $u) => $open($d) && $can('sales_invoice', $u),
                fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'sales_invoice', $u, fn ($r) => (string) $r->qty,
                    ['update_stock' => ! SellingChain::company($d)->uses_delivery_notes]),
                __('Invoice created as a draft.')),
        ];
    }
}
