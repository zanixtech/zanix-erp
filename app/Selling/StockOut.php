<?php

namespace App\Selling;

use App\Inventory\BatchSerial;
use App\Inventory\StockAccounts;
use App\Inventory\StockLedger;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Goods leaving stock for a customer (spec §6.3: the Delivery Note, or an
 * invoice doing its job): stock out of each row's warehouse, a bundle's
 * components instead of the bundle, serials followed, batches kept above
 * zero, and the cost of goods sold posted against the stock account.
 */
class StockOut
{
    public function __construct(private readonly StockLedger $stock) {}

    /** @return list<array<string, mixed>> the ledger lines for the cost of what left stock */
    public function post(Document $voucher, Company $company, $rows, string $date): array
    {
        $moves = [];
        foreach ($rows as $row) {
            $item = DB::table('items')->find($row->item_id);
            $bundle = DB::table('product_bundles')->where(['item_id' => $item->id, 'is_enabled' => true])->value('id');
            $parts = $bundle
                ? DB::table('product_bundle_items')->where(['parent_type' => 'product_bundle', 'parent_id' => $bundle])->get()->map(fn ($c) => [(int) $c->item_id, bcmul((string) $row->stock_qty, (string) $c->qty, 6), null])->all()
                : ($item->is_stock_item ? [[(int) $item->id, (string) $row->stock_qty, $row->batch_id ?? null]] : []);
            foreach ($parts as [$itemId, $qty, $batch]) {
                $moves[] = ['item_id' => $itemId, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => bcmul($qty, '-1', 6), 'batch_id' => $batch,
                    'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) (($row->expense_account_id ?? null) ?: $company->default_cogs_account_id), 'cost_center_id' => $row->cost_center_id];
            }
        }
        if (! $moves) {
            return [];
        }

        $values = $this->stock->post($voucher, $company->id, $date, $moves);
        $this->serialsAndBatches($voucher, $rows);

        $lines = [];
        foreach ($moves as $i => $move) {
            $cost = ltrim($values[$i], '-');
            if (bccomp($cost, '0', 3) === 0) {
                continue;
            }
            $lines[] = ['account_id' => (int) $move['expense_account_id'], 'debit' => $cost, 'credit' => '0', 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
            $lines[] = ['account_id' => (int) StockAccounts::of($company, $move['warehouse_id']), 'debit' => '0', 'credit' => $cost, 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
        }

        return $lines;
    }

    public function cancel(Document $voucher): void
    {
        $this->stock->cancel($voucher);
        app(BatchSerial::class)->cancel(DB::table('stock_ledger_entries')->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->getKey()])->pluck('id')->all());
    }

    private function serialsAndBatches(Document $voucher, $rows): void
    {
        $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->getKey(), 'is_cancelled' => false])->orderBy('id')->get();
        foreach ($rows as $row) {
            if ($serials = BatchSerial::parse($row->serial_nos ?? null)) {
                foreach ($sles->where('voucher_detail_id', $row->getKey()) as $sle) {
                    app(BatchSerial::class)->move($sle, $serials, (int) $row->item_id, $row->batch_id ? (int) $row->batch_id : null);
                }
            }
        }
        foreach ($sles->whereNotNull('batch_id')->unique(fn ($s) => $s->batch_id.'-'.$s->warehouse_id) as $pair) {
            if ($short = app(BatchSerial::class)->firstShortage((int) $pair->batch_id, (int) $pair->warehouse_id)) {
                throw ValidationException::withMessages(['items' => __('Batch :batch would go below zero in :warehouse on :date (after :voucher).', [
                    'batch' => DB::table('batches')->where('id', $pair->batch_id)->value('batch_no'), 'warehouse' => DB::table('warehouses')->where('id', $pair->warehouse_id)->value('warehouse_name'),
                    'date' => $short['date'], 'voucher' => $short['voucher'],
                ])]);
            }
        }
    }
}
