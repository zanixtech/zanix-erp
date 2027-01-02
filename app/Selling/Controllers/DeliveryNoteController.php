<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\DamagedGoods;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\SellingChain;
use App\Selling\StockOut;
use App\Selling\Visits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Delivery Note (spec §6.3, ERPNext style): the goods leave stock and their
 * cost is posted; the invoice made from it posts the sale and doesn't move
 * stock again.
 */
class DeliveryNoteController extends TransactionController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly GeneralLedger $ledger,
        private readonly StockOut $stockOut,
    ) {}

    protected function hasCogsAccount(): bool
    {
        return true;
    }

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

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        $isBundle = Bundles::is((int) $item->id);
        if (! $item->is_stock_item && ! $isBundle) {
            return [];
        }
        $warehouse = DB::table('warehouses')->find($row['warehouse_id'] ?? null);
        if (! $warehouse || (int) $warehouse->company_id !== $company->id || $warehouse->is_group || $warehouse->is_transit) {
            return ["items.{$i}.warehouse_id" => __('Row :n: choose the warehouse the goods leave from (or one above the table).', ['n' => $n])];
        }
        if ($warehouse->is_damaged) {
            return ["items.{$i}.warehouse_id" => DamagedGoods::notForSale($n, $warehouse)];
        }

        return $isBundle ? [] : app(BatchSerial::class)->rowErrors("items.{$i}", $n, $item, $row + ['qty_in_stock_unit' => $row['stock_qty'] ?? '0', 'from_warehouse_id' => $warehouse->id],
            Carbon::parse($data['posting_date'])->toDateString());
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        return SellingChain::linkErrors($data, ['so_detail_id' => ['sales_order_items', 'sales_orders']]);
    }

    public function beforeSubmit(Document $document): void
    {
        parent::beforeSubmit($document);
        Visits::requireCheckIn((int) $document->company_id, (int) $document->customer_id);
        $company = Company::query()->findOrFail($document->company_id);
        if (! $company->default_inventory_account_id || ! $company->default_cogs_account_id) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock and cost of goods sold accounts (Setup → Company → Stock) first.')]);
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $date = $document->posting_date->toDateString();
        if ($lines = $this->stockOut->post($document, $company, $this->documents->rows($document, 'items')->values(), $date)) {
            $this->ledger->post($document, $company->id, $date, $lines, auth()->user());
        }
        app(SellingChain::class)->apply($document, 1, ['so_detail_id' => ['sales_order_items', 'delivered_qty', 'sales_order']]);
        app(SellingChain::class)->refresh('delivery_note', $document->getKey());
    }

    public function beforeCancel(Document $document): void
    {
        $rows = DB::table('delivery_note_items')->where(['parent_type' => 'delivery_note', 'parent_id' => $document->getKey()])->pluck('id');
        $invoices = DB::table('sales_invoice_items')->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.parent_id')
            ->whereIn('dn_detail_id', $rows)->where('sales_invoices.docstatus', 1)->pluck('sales_invoices.name')->unique();
        if ($invoices->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('This delivery was already invoiced (:names). Cancel the invoices first.', ['names' => $invoices->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        $this->stockOut->cancel($document);
        $this->ledger->reverse($document, auth()->user());
        app(SellingChain::class)->apply($document, -1, ['so_detail_id' => ['sales_order_items', 'delivered_qty', 'sales_order']]);
        DB::table('delivery_notes')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        return [new DocumentAction('makeInvoice', __('Make Invoice'), 'heroicon-o-document-currency-dollar',
            fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && $d->status === 'To Bill'
                && app(Permissions::class)->can($u, DocType::named('sales_invoice'), PermissionType::Create),
            fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'sales_invoice', $u, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => false]),
            __('Invoice created as a draft.'))];
    }
}
