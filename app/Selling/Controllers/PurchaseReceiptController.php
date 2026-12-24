<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Accounting\Taxes\TaxCalculator;
use App\Inventory\BatchSerial;
use App\Inventory\Controllers\LandedCostController;
use App\Inventory\StockAccounts;
use App\Inventory\StockLedger;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase Receipt (spec §6.3, ERPNext style): the goods enter stock at their
 * cost, against "received not billed"; the supplier's invoice made from it
 * moves that amount to what is owed to the supplier.
 */
class PurchaseReceiptController extends TransactionController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly GeneralLedger $ledger,
        private readonly StockLedger $stock,
    ) {}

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
            $data['items'][$i]['base_net_amount'] = TaxCalculator::round(bcmul((string) ($row['net_amount'] ?? '0'), (string) ($data['conversion_rate'] ?: '1'), 9));
        }

        return $data;
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        if (! $item->is_stock_item) {
            return [];
        }
        $warehouse = DB::table('warehouses')->find($row['warehouse_id'] ?? null);
        if (! $warehouse || (int) $warehouse->company_id !== $company->id || $warehouse->is_group || $warehouse->is_transit) {
            return ["items.{$i}.warehouse_id" => __('Row :n: choose the warehouse the goods go into (or one above the table).', ['n' => $n])];
        }

        return app(BatchSerial::class)->rowErrors("items.{$i}", $n, $item, $row + ['qty_in_stock_unit' => $row['stock_qty'] ?? '0', 'from_warehouse_id' => null],
            Carbon::parse($data['posting_date'])->toDateString());
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        return SellingChain::linkErrors($data, ['po_detail_id' => ['purchase_order_items', 'purchase_orders']]);
    }

    public function beforeSubmit(Document $document): void
    {
        parent::beforeSubmit($document);
        $company = Company::query()->findOrFail($document->company_id);
        if (! $company->default_inventory_account_id || ! $company->stock_received_not_billed_account_id) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock account and "received not billed" account (Setup → Company) first.')]);
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $date = $document->posting_date->toDateString();
        $rows = $this->documents->rows($document, 'items')->values();

        $moves = [];
        foreach ($rows as $r => $row) {
            $item = DB::table('items')->find($row->item_id);
            if ($item->is_stock_item && bccomp((string) $row->stock_qty, '0', 6) > 0) {
                $moves[$r] = ['item_id' => (int) $item->id, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => (string) $row->stock_qty, 'batch_id' => $row->batch_id,
                    'incoming_rate' => bcdiv((string) $row->base_net_amount, (string) $row->stock_qty, 9),
                    'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) $company->stock_received_not_billed_account_id, 'cost_center_id' => $row->cost_center_id];
            }
        }

        if ($moves) {
            $values = array_combine(array_keys($moves), $this->stock->post($document, $company->id, $date, array_values($moves)));
            $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => 'purchase_receipt', 'voucher_id' => $document->getKey()])->get();
            foreach ($rows as $row) {
                if ($serials = BatchSerial::parse($row->serial_nos)) {
                    foreach ($sles->where('voucher_detail_id', $row->getKey()) as $sle) {
                        app(BatchSerial::class)->move($sle, $serials, (int) $row->item_id, $row->batch_id ? (int) $row->batch_id : null);
                    }
                }
            }

            $lines = [];
            foreach ($values as $r => $value) {
                $row = $rows[$r];
                $booked = (string) $row->base_net_amount;
                $lines[] = ['account_id' => (int) StockAccounts::of($company, $row->warehouse_id ? (int) $row->warehouse_id : null), 'debit' => $value, 'credit' => '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
                if (bccomp($rest = bcsub($booked, $value, 3), '0', 3) !== 0) {
                    $lines[] = ['account_id' => (int) $company->stock_adjustment_account_id, 'debit' => bccomp($rest, '0', 3) > 0 ? $rest : '0', 'credit' => bccomp($rest, '0', 3) < 0 ? ltrim($rest, '-') : '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey()];
                }
                $lines[] = ['account_id' => (int) $company->stock_received_not_billed_account_id, 'debit' => '0', 'credit' => $booked, 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey()];
            }
            $this->ledger->post($document, $company->id, $date, $lines, auth()->user());
        }

        app(SellingChain::class)->apply($document, 1, ['po_detail_id' => ['purchase_order_items', 'received_qty', 'purchase_order']]);
        app(SellingChain::class)->refresh('purchase_receipt', $document->getKey());
    }

    public function beforeCancel(Document $document): void
    {
        $rows = DB::table('purchase_receipt_items')->where(['parent_type' => 'purchase_receipt', 'parent_id' => $document->getKey()])->pluck('id');
        $invoices = DB::table('purchase_invoice_items')->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_invoice_items.parent_id')
            ->whereIn('pr_detail_id', $rows)->where('purchase_invoices.docstatus', 1)->pluck('purchase_invoices.name')->unique();
        if ($invoices->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('This receipt was already invoiced (:names). Cancel the invoices first.', ['names' => $invoices->join(', ')])]);
        }
        if (($vouchers = LandedCostController::on('purchase_receipt', $rows->all()))->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('Landed costs were added to this receipt (:names). Cancel them first.', ['names' => $vouchers->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        $this->stock->cancel($document);
        app(BatchSerial::class)->cancel(DB::table('stock_ledger_entries')->where(['voucher_type' => 'purchase_receipt', 'voucher_id' => $document->getKey()])->pluck('id')->all());
        $this->ledger->reverse($document, auth()->user());
        app(SellingChain::class)->apply($document, -1, ['po_detail_id' => ['purchase_order_items', 'received_qty', 'purchase_order']]);
        DB::table('purchase_receipts')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    public function actions(): array
    {
        return [new DocumentAction('makeInvoice', __('Make Purchase Invoice'), 'heroicon-o-document-currency-dollar',
            fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && $d->status === 'To Bill'
                && app(Permissions::class)->can($u, DocType::named('purchase_invoice'), PermissionType::Create),
            fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'purchase_invoice', $u, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => false]),
            __('Purchase invoice created as a draft.'))];
    }
}
