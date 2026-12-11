<?php

namespace App\ErpNext;

use Illuminate\Support\Facades\DB;

/**
 * What ERPNext's invoices bring over without their rows: each stock movement's
 * invoice row (a return brings back what its row took out, at that cost; a
 * landed cost finds the receipt's row) and each sold row's cost-of-goods
 * account (where a return puts the cost back) and a row's batch when its
 * movement has the only one (ERPNext 15 keeps it in a bundle). Only fills
 * what is empty.
 */
final class RowLinks
{
    /** @return array{stock: int, batches: int, cost_accounts: int} how many were filled */
    public static function fill(): array
    {
        return ['stock' => self::stock(), 'batches' => self::batches(), 'cost_accounts' => self::costAccounts()];
    }

    /** A row without a batch takes its movements' batch, when they have exactly one. */
    private static function batches(): int
    {
        $filled = 0;
        foreach (['sales_invoice', 'purchase_invoice'] as $type) {
            $batches = DB::table('stock_ledger_entries')->join($type.'_items as row', 'row.id', '=', 'stock_ledger_entries.voucher_detail_id')
                ->where(['stock_ledger_entries.voucher_type' => $type, 'stock_ledger_entries.is_cancelled' => false])->whereNull('row.batch_id')
                ->groupBy('row.id')->havingRaw('count(distinct stock_ledger_entries.batch_id) = 1 and count(*) = count(stock_ledger_entries.batch_id)')
                ->selectRaw('row.id, min(stock_ledger_entries.batch_id) as batch_id')->pluck('batch_id', 'id');
            foreach ($batches as $rowId => $batchId) {
                $filled += DB::table($type.'_items')->where('id', $rowId)->update(['batch_id' => $batchId]);
            }
        }

        return $filled;
    }

    /** Each movement with no row takes its invoice's row of the same item and warehouse (the one with its quantity first, each row once). */
    private static function stock(): int
    {
        $filled = 0;
        foreach (['sales_invoice', 'purchase_invoice'] as $type) {
            $moves = DB::table('stock_ledger_entries')->where('voucher_type', $type)->whereNull('voucher_detail_id')
                ->orderBy('voucher_id')->orderBy('id')->get(['id', 'voucher_id', 'item_id', 'warehouse_id', 'actual_qty']);
            foreach ($moves->groupBy('voucher_id') as $voucherId => $voucherMoves) {
                $rows = DB::table($type.'_items')->where(['parent_type' => $type, 'parent_id' => $voucherId])->orderBy('idx')->get(['id', 'item_id', 'warehouse_id', 'stock_qty']);
                $taken = [];
                foreach ($voucherMoves as $move) {
                    $candidates = $rows->filter(fn ($r) => ! isset($taken[$r->id]) && (int) $r->item_id === (int) $move->item_id && (int) $r->warehouse_id === (int) $move->warehouse_id);
                    $row = $candidates->first(fn ($r) => bccomp(ltrim((string) $move->actual_qty, '-'), (string) $r->stock_qty, 6) === 0) ?? $candidates->first();
                    if ($row) {
                        $taken[$row->id] = true;
                        $filled += DB::table('stock_ledger_entries')->where('id', $move->id)->update(['voucher_detail_id' => $row->id]);
                    }
                }
            }
        }

        return $filled;
    }

    /** A sold row with no cost-of-goods account takes the one its invoice posted its cost to, when there was exactly one. */
    private static function costAccounts(): int
    {
        $accounts = DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['gl_entries.voucher_type' => 'sales_invoice', 'gl_entries.is_cancelled' => false, 'accounts.account_type' => 'Cost of Goods Sold'])
            ->groupBy('gl_entries.voucher_id')->havingRaw('count(distinct gl_entries.account_id) = 1')
            ->selectRaw('gl_entries.voucher_id, min(gl_entries.account_id) as account_id')->pluck('account_id', 'voucher_id');
        $filled = 0;
        foreach ($accounts as $invoiceId => $accountId) {
            $filled += DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoiceId])->whereNull('expense_account_id')
                ->update(['expense_account_id' => $accountId]);
        }

        return $filled;
    }
}
