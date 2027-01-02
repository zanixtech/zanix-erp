<?php

namespace App\Selling;

use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\StockAccounts;
use App\Inventory\StockLedger;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Collection;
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
            $bundle = Bundles::parts((int) $item->id);
            $parts = $bundle !== null
                ? array_map(fn (int $id, string $qty) => [$id, bcmul((string) $row->stock_qty, $qty, 6), null], array_keys($bundle), $bundle)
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

    /**
     * Goods of this voucher the customer didn't take: back to the warehouse they left, at the cost they left at.
     *
     * @param  array<int, array{share: string, serials: list<string>}>  $back  row id => the part of it that came back (0 to 1)
     * @return list<array<string, mixed>> the ledger lines that take their cost back
     */
    public function bringBack(Document $voucher, Company $company, array $back, string $date): array
    {
        $moves = [];
        foreach ($this->entries($voucher)->where('actual_qty', '<', 0)->whereIn('voucher_detail_id', array_keys($back)) as $left) {
            $out = ltrim((string) $left->actual_qty, '-');
            $moves[] = ['item_id' => (int) $left->item_id, 'warehouse_id' => (int) $left->warehouse_id, 'qty' => bcadd(bcmul($out, $back[$left->voucher_detail_id]['share'], 12), '0.0000005', 6), 'batch_id' => $left->batch_id,
                'incoming_rate' => bcdiv(ltrim((string) $left->stock_value_difference, '-'), $out, 9), 'voucher_detail_id' => (int) $left->voucher_detail_id,
                'expense_account_id' => (int) $left->expense_account_id, 'cost_center_id' => $left->cost_center_id];
        }
        if (! $moves) {
            return [];
        }
        $values = $this->stock->post($voucher, $company->id, $date, $moves);
        foreach ($this->entries($voucher)->where('actual_qty', '>', 0) as $entry) {
            if ($serials = $back[$entry->voucher_detail_id]['serials'] ?? []) {
                app(BatchSerial::class)->move($entry, $serials, (int) $entry->item_id, $entry->batch_id ? (int) $entry->batch_id : null);
            }
        }

        $lines = [];
        foreach ($moves as $i => $move) {
            if (bccomp($values[$i], '0', 3) !== 0) {
                $lines[] = ['account_id' => (int) StockAccounts::of($company, $move['warehouse_id']), 'debit' => $values[$i], 'credit' => '0', 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
                $lines[] = ['account_id' => $move['expense_account_id'], 'debit' => '0', 'credit' => $values[$i], 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
            }
        }

        return $lines;
    }

    private function entries(Document $voucher): Collection
    {
        return DB::table('stock_ledger_entries')->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->getKey(), 'is_cancelled' => false])->orderBy('id')->get();
    }

    public function cancel(Document $voucher): void
    {
        $this->stock->cancel($voucher);
        app(BatchSerial::class)->cancel(DB::table('stock_ledger_entries')->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->getKey()])->pluck('id')->all());
    }

    private function serialsAndBatches(Document $voucher, $rows): void
    {
        $sles = $this->entries($voucher);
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
