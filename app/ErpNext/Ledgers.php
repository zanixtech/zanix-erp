<?php

namespace App\ErpNext;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * ERPNext's own accounting and stock entries for the documents History
 * brought over, copied one for one in their original order, then each item's
 * stock balance per warehouse and the numbering counters. Zanix's reports and
 * its next stock movements carry on from these figures.
 */
class Ledgers
{
    /** ERPNext doctype => Zanix doctype (returns are told apart by History::voucher). */
    public const VOUCHER_TYPES = [
        'Sales Invoice' => 'sales_invoice', 'Purchase Invoice' => 'purchase_invoice', 'Payment Entry' => 'payment_entry', 'Journal Entry' => 'journal_entry',
        'Stock Entry' => 'stock_entry', 'Stock Reconciliation' => 'stock_reconciliation', 'Period Closing Voucher' => 'year_closing',
    ];

    private const CHUNK = 2000;

    public function __construct(private readonly Source $source, private readonly Links $links, private readonly ImportReport $report, private readonly History $history) {}

    public function import(Company $company): void
    {
        if (! $this->source->has('GL Entry')) {
            return; // nothing was ever posted
        }
        $erpCompany = $this->source->companyRow()->name;
        $done = DB::table('gl_entries')->select('voucher_type', 'voucher_id')->distinct()->get()->map(fn ($r) => $r->voucher_type.'#'.$r->voucher_id)->flip();
        $stockDone = DB::table('stock_ledger_entries')->select('voucher_type', 'voucher_id')->distinct()->get()->map(fn ($r) => $r->voucher_type.'#'.$r->voucher_id)->flip();

        $this->accounting($company, $erpCompany, $done);
        $this->stock($company, $erpCompany, $stockDone);
        $this->bins($erpCompany);
        $this->counters();
    }

    private function accounting(Company $company, string $erpCompany, $done): void
    {
        $missing = [];
        $this->source->slices('GL Entry', ['company' => $erpCompany, 'is_cancelled' => 0], ['posting_date', 'creation', 'name'], self::CHUNK, function ($rows) use ($company, $done, &$missing) {
            $insert = [];
            foreach ($rows as $g) {
                [$type, $id] = $this->history->voucher($g->voucher_type, $g->voucher_no);
                if (! $id) {
                    $missing[$g->voucher_type] = ($missing[$g->voucher_type] ?? 0) + 1;

                    continue;
                }
                if ($done->has("{$type}#{$id}")) {
                    continue; // brought over by an earlier run
                }
                $insert[] = [
                    'company_id' => $company->id, 'posting_date' => $g->posting_date, 'fiscal_year_id' => $this->links->get('Fiscal Year', $g->fiscal_year) ?? $this->year($company->id, $g->posting_date),
                    'account_id' => $this->links->get('Account', $g->account), 'cost_center_id' => $this->links->get('Cost Center', $g->cost_center),
                    'debit' => Masters::amount($g->debit), 'credit' => Masters::amount($g->credit),
                    'account_currency_id' => $this->currency($g->account_currency) ?? $company->default_currency_id,
                    'debit_in_account_currency' => Masters::amount($g->debit_in_account_currency), 'credit_in_account_currency' => Masters::amount($g->credit_in_account_currency),
                    'exchange_rate' => (float) $g->debit != 0 && (float) $g->debit_in_account_currency != 0 ? bcdiv((string) $g->debit, (string) $g->debit_in_account_currency, 9)
                        : ((float) $g->credit != 0 && (float) $g->credit_in_account_currency != 0 ? bcdiv((string) $g->credit, (string) $g->credit_in_account_currency, 9) : '1'),
                    'voucher_type' => $type, 'voucher_id' => $id, 'voucher_no' => $g->voucher_no, 'voucher_detail_id' => null,
                    'remarks' => filled($g->remarks) ? mb_substr($g->remarks, 0, 1000) : null, 'is_cancelled' => false, 'created_at' => $g->creation,
                    'party_type' => in_array($g->party_type, ['Customer', 'Supplier'], true) ? strtolower($g->party_type) : null,
                    'party_id' => in_array($g->party_type, ['Customer', 'Supplier'], true) ? $this->links->get($g->party_type, $g->party) : null,
                ];
                $this->report->count(__('Accounting entries'));
            }
            $insert && DB::table('gl_entries')->insert($insert);
        }, ['posting_date', 'creation', 'voucher_type', 'voucher_no', 'fiscal_year', 'account', 'cost_center', 'debit', 'credit', 'account_currency',
            'debit_in_account_currency', 'credit_in_account_currency', 'remarks', 'party_type', 'party']);

        foreach ($missing as $type => $n) {
            $this->report->skip(__('Accounting entries of documents that didn\'t come over: balances will differ from ERPNext until they do'), "{$n} × {$type}");
        }
    }

    private function stock(Company $company, string $erpCompany, $done): void
    {
        $bundles = $this->source->has('Serial and Batch Entry')
            ? $this->source->table('Serial and Batch Entry')->whereNotNull('batch_no')->get(['parent', 'batch_no'])->groupBy('parent') : collect();

        $after = []; // item@warehouse => quantity after the last movement so far
        $columns = ['posting_date', 'creation', 'modified', 'voucher_type', 'voucher_no', 'item_code', 'warehouse', 'actual_qty', 'incoming_rate', 'qty_after_transaction',
            'valuation_rate', 'stock_value', 'stock_value_difference', 'stock_queue', ...array_filter(['batch_no', 'serial_and_batch_bundle'], fn ($c) => $this->source->hasColumn('Stock Ledger Entry', $c))];
        $this->source->slices('Stock Ledger Entry', ['company' => $erpCompany, 'is_cancelled' => 0], ['posting_date', 'posting_time', 'creation', 'name'], self::CHUNK, function ($rows) use ($company, $done, $bundles, &$after) {
            $insert = [];
            foreach ($rows as $s) {
                $place = $s->item_code.'@'.$s->warehouse;
                $before = $after[$place] ?? '0';
                $after[$place] = (string) $s->qty_after_transaction;
                // A count: ERPNext records no movement, only the counted quantity; Zanix records the difference and the count.
                $count = $s->voucher_type === 'Stock Reconciliation';
                $qty = $count ? bcsub((string) $s->qty_after_transaction, $before, 6) : bcadd((string) $s->actual_qty, '0', 6);

                [$type, $id] = $this->history->voucher($s->voucher_type, $s->voucher_no);
                if (! $id || $done->has("{$type}#{$id}")) {
                    $id || $this->report->skip(__('Stock entries of documents that didn\'t come over'), "{$s->voucher_type} {$s->voucher_no}");

                    continue;
                }
                // ERPNext 15 keeps batches in a bundle; one batch per movement maps across, several are left on the movement without a batch.
                $batch = filled($s->batch_no ?? null) ? $s->batch_no : null;
                if (! $batch && filled($s->serial_and_batch_bundle ?? null) && ($in = $bundles[$s->serial_and_batch_bundle] ?? collect())->isNotEmpty()) {
                    $batch = $in->pluck('batch_no')->unique()->count() === 1 ? $in->first()->batch_no : null;
                    $batch || $this->report->skip(__('Stock movements with several batches (kept without a batch; quantities and values are exact)'), "{$s->voucher_no}: {$s->item_code}");
                }
                $insert[] = [
                    'company_id' => $company->id, 'item_id' => $this->links->get('Item', $s->item_code), 'warehouse_id' => $this->links->get('Warehouse', $s->warehouse),
                    'posting_date' => $s->posting_date, 'voucher_type' => $type, 'voucher_id' => $id, 'voucher_no' => $s->voucher_no, 'voucher_detail_id' => null,
                    'actual_qty' => $qty, 'incoming_rate' => $s->incoming_rate,
                    'reconcile_qty' => $count ? bcadd((string) $s->qty_after_transaction, '0', 6) : null, 'reconcile_rate' => $count ? $s->valuation_rate : null, 'qty_after_transaction' => bcadd((string) $s->qty_after_transaction, '0', 6),
                    'valuation_rate' => $s->valuation_rate, 'stock_value' => Masters::amount($s->stock_value), 'stock_value_difference' => Masters::amount($s->stock_value_difference),
                    'stock_queue' => json_encode(array_map(fn ($q) => [(string) $q[0], (string) $q[1]], json_decode($s->stock_queue ?: '[]', true) ?: [])),
                    'batch_id' => $this->links->get('Batch', $batch), 'is_cancelled' => false, 'created_at' => $s->creation, 'updated_at' => $s->modified,
                ];
                $this->report->count(__('Stock movements'));
            }
            $insert && DB::table('stock_ledger_entries')->insert($insert);
        }, $columns);
    }

    /** Each item's quantity and value per warehouse, as ERPNext had them. */
    private function bins(string $erpCompany): void
    {
        $warehouses = $this->source->table('Warehouse')->where('company', $erpCompany)->pluck('name');
        foreach ($this->source->table('Bin')->whereIn('warehouse', $warehouses)->get() as $b) {
            $item = $this->links->get('Item', $b->item_code);
            $warehouse = $this->links->get('Warehouse', $b->warehouse);
            if ($item && $warehouse) {
                DB::table('bins')->updateOrInsert(['item_id' => $item, 'warehouse_id' => $warehouse], [
                    'actual_qty' => bcadd((string) $b->actual_qty, '0', 6), 'valuation_rate' => $b->valuation_rate, 'stock_value' => Masters::amount($b->stock_value),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /** Numbering carries on after the highest imported number of each series, so a new ACC-SINV-2026-… never repeats one. */
    private function counters(): void
    {
        $highest = [];
        foreach (['sales_invoices', 'purchase_invoices', 'sales_returns', 'purchase_returns', 'payment_entries', 'journal_entries', 'stock_entries', 'stock_reconciliations', 'year_closings'] as $table) {
            foreach (DB::table($table)->pluck('name') as $name) {
                if (preg_match('/^(.*?)(\d+)$/', (string) $name, $m)) {
                    $highest[$m[1]] = max($highest[$m[1]] ?? 0, (int) $m[2]);
                }
            }
        }
        foreach ($highest as $prefix => $number) {
            DB::statement('insert into naming_series_counters (prefix, current) values (?, ?) on conflict (prefix) do update set current = greatest(naming_series_counters.current, excluded.current)', [$prefix, $number]);
        }
    }

    private function year(int $companyId, string $date): ?int
    {
        return DB::table('fiscal_years')->where('company_id', $companyId)->where('year_start_date', '<=', $date)->where('year_end_date', '>=', $date)->value('id');
    }

    private function currency(?string $code): ?int
    {
        static $ids = [];

        return $code ? ($ids[$code] ??= DB::table('currencies')->where('code', $code)->value('id')) : null;
    }
}
