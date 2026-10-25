<?php

namespace App\Inventory;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Batch and serial numbers (spec §6.2). Batch quantities are the sum of the
 * batch's movements per warehouse; a serial's location on a date is its last
 * movement up to that date. Both are recalculated from movements, so
 * cancelling or back-dating can't leave them wrong.
 */
class BatchSerial
{
    /** @return list<string> serial numbers from a text field, one per line (or separated by commas) */
    public static function parse(?string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) $text) ?: []), fn ($s) => $s !== ''));
    }

    /** Quantity of a batch in a warehouse at the end of $date. */
    public function batchQty(int $batchId, int $warehouseId, string $date, ?array $excludeVoucher = null): string
    {
        $sum = DB::table('stock_ledger_entries')->where(['batch_id' => $batchId, 'warehouse_id' => $warehouseId, 'is_cancelled' => false])
            ->where('posting_date', '<=', $date)
            ->when($excludeVoucher, fn ($q) => $q->where(fn ($w) => $w->where('voucher_type', '<>', $excludeVoucher[0])->orWhere('voucher_id', '<>', $excludeVoucher[1])))
            ->sum('actual_qty');

        return bcadd((string) $sum, '0', 6);
    }

    /** The first date on which a batch goes below zero in a warehouse, if any. */
    public function firstShortage(int $batchId, int $warehouseId): ?array
    {
        $running = '0';
        foreach (DB::table('stock_ledger_entries')->where(['batch_id' => $batchId, 'warehouse_id' => $warehouseId, 'is_cancelled' => false])
            ->orderBy('posting_date')->orderBy('id')->get(['posting_date', 'actual_qty', 'voucher_no']) as $row) {
            $running = bcadd($running, (string) $row->actual_qty, 6);
            if (bccomp($running, '-0.000001', 6) < 0) {
                return ['date' => (string) $row->posting_date, 'qty' => $running, 'voucher' => $row->voucher_no];
            }
        }

        return null;
    }

    /** Where a serial is at the end of $date (null: not in stock), and whether it moves after that date. */
    public function serialAt(int $serialId, string $date): array
    {
        $last = DB::table('serial_no_moves')->where(['serial_no_id' => $serialId, 'is_cancelled' => false])->where('posting_date', '<=', $date)
            ->orderByDesc('posting_date')->orderByDesc('id')->first();
        $later = DB::table('serial_no_moves')->where(['serial_no_id' => $serialId, 'is_cancelled' => false])->where('posting_date', '>', $date)->exists();

        return ['warehouse_id' => $last && $last->direction > 0 ? (int) $last->warehouse_id : null, 'moves_later' => $later];
    }

    /** Records serial movements for a ledger entry and creates serials received for the first time. */
    public function move(object $sle, array $serials, int $itemId, ?int $batchId): void
    {
        $direction = bccomp((string) $sle->actual_qty, '0', 6) > 0 ? 1 : -1;
        foreach ($serials as $serial) {
            $id = DB::table('serial_nos')->where(['item_id' => $itemId, 'serial_no' => $serial])->value('id')
                ?? DB::table('serial_nos')->insertGetId(['item_id' => $itemId, 'serial_no' => $serial, 'batch_id' => $batchId, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('serial_no_moves')->insert(['serial_no_id' => $id, 'stock_ledger_entry_id' => $sle->id, 'warehouse_id' => $sle->warehouse_id,
                'posting_date' => Carbon::parse($sle->posting_date)->toDateString(), 'direction' => $direction]);
            $this->refresh($id);
        }
    }

    /** Marks a voucher's serial movements cancelled and refreshes those serials. */
    public function cancel(array $sleIds): void
    {
        $serials = DB::table('serial_no_moves')->whereIn('stock_ledger_entry_id', $sleIds)->pluck('serial_no_id')->unique();
        DB::table('serial_no_moves')->whereIn('stock_ledger_entry_id', $sleIds)->update(['is_cancelled' => true]);
        $serials->each(fn ($id) => $this->refresh((int) $id));
    }

    private function refresh(int $serialId): void
    {
        $last = DB::table('serial_no_moves')->where(['serial_no_id' => $serialId, 'is_cancelled' => false])->orderByDesc('posting_date')->orderByDesc('id')->first();
        DB::table('serial_nos')->where('id', $serialId)->update([
            'warehouse_id' => $last && $last->direction > 0 ? $last->warehouse_id : null,
            'status' => ! $last ? 'Inactive' : ($last->direction > 0 ? 'Active' : 'Delivered'),
            'updated_at' => now(),
        ]);
    }

    /**
     * Batch and serial checks for one stock row (stock entries, invoices that move stock).
     * $row: batch_id, serial_nos, qty_in_stock_unit, from_warehouse_id (null when stock comes in).
     *
     * @return array<string, string> errors keyed under $key
     */
    public function rowErrors(string $key, int $n, object $item, array $row, string $date): array
    {
        $qty = bcadd((string) ($row['qty_in_stock_unit'] ?? '0'), '0', 6);
        $from = $row['from_warehouse_id'] ?? null;
        $errors = [];
        $tool = $this;

        if ($item->has_batch_no) {
            $batch = DB::table('batches')->find($row['batch_id'] ?? null);
            if (! $batch || (int) $batch->item_id !== (int) $item->id || ! $batch->is_enabled) {
                return ["{$key}.batch_id" => __('Row :n: :item uses batch numbers; choose its batch.', ['n' => $n, 'item' => $item->item_name])];
            }
            if ($from && $batch->expiry_date && $batch->expiry_date < $date) {
                $errors["{$key}.batch_id"] = __('Row :n: batch :batch expired on :date, so it can\'t be issued or transferred.', ['n' => $n, 'batch' => $batch->batch_no, 'date' => $batch->expiry_date]);
            } elseif ($from && bccomp($left = $tool->batchQty($batch->id, (int) $from, $date), $qty, 6) < 0) {
                $errors["{$key}.qty"] = __('Row :n: batch :batch has only :left in :warehouse on :date.', [
                    'n' => $n, 'batch' => $batch->batch_no, 'left' => rtrim(rtrim($left, '0'), '.') ?: '0', 'warehouse' => DB::table('warehouses')->where('id', $from)->value('warehouse_name'), 'date' => $date,
                ]);
            }
        }

        if ($item->has_serial_no) {
            $serials = BatchSerial::parse($row['serial_nos'] ?? null);
            if (bccomp((string) count($serials), $qty, 6) !== 0) {
                return $errors + ["{$key}.serial_nos" => __('Row :n: :item uses serial numbers: enter :qty, one per line (there are :count).', ['n' => $n, 'item' => $item->item_name, 'qty' => rtrim(rtrim($qty, '0'), '.'), 'count' => count($serials)])];
            }
            if (count($serials) !== count(array_unique($serials))) {
                return $errors + ["{$key}.serial_nos" => __('Row :n: a serial number is listed twice.', ['n' => $n])];
            }
            foreach ($serials as $serial) {
                $id = DB::table('serial_nos')->where(['item_id' => $item->id, 'serial_no' => $serial])->value('id');
                $at = $id ? $tool->serialAt((int) $id, $date) : ['warehouse_id' => null, 'moves_later' => false];
                $problem = match (true) {
                    $at['moves_later'] => __(':serial has movements after :date; enter this one later or cancel those first.', ['serial' => $serial, 'date' => $date]),
                    $from && ! $id => __(':serial isn\'t a serial number of this item.', ['serial' => $serial]),
                    $from && $at['warehouse_id'] !== (int) $from => __(':serial isn\'t in :warehouse on :date.', ['serial' => $serial, 'warehouse' => DB::table('warehouses')->where('id', $from)->value('warehouse_name'), 'date' => $date]),
                    ! $from && $at['warehouse_id'] !== null => __(':serial is already in stock (:warehouse).', ['serial' => $serial, 'warehouse' => DB::table('warehouses')->where('id', $at['warehouse_id'])->value('warehouse_name')]),
                    default => null,
                };
                if ($problem) {
                    return $errors + ["{$key}.serial_nos" => __('Row :n:', ['n' => $n]).' '.$problem];
                }
            }
        }

        return $errors;
    }
}
