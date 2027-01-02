<?php

namespace App\Inventory;

use App\Accounting\GeneralLedger;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Printing\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The stock ledger (spec §6.2). Each movement is a row with the quantity,
 * value and rate after it. A movement dated before later ones recalculates
 * those later rows; when that changes what an already-posted voucher cost,
 * a correcting ledger entry is posted under that voucher, so its own
 * cancellation reverses the correction too. Nothing is deleted: cancelled
 * movements are marked and the rest recalculated.
 */
class StockLedger
{
    private const EPSILON = '0.000001';

    /** While true, stock may go below zero even where the company blocks it: offline till sales (spec §6.4), which are flagged instead. */
    public static bool $allowNegative = false;

    /** Movements whose own value change is posted by the caller, not corrected (e.g. a receipt re-costed by landed costs). */
    private array $skip = [];

    /** False while the caller posts every correction itself (recalculate()). */
    private bool $corrects = true;

    public function __construct(private readonly GeneralLedger $ledger) {}

    /**
     * @param  list<array{item_id: int, warehouse_id: int, qty: string, incoming_rate?: ?string, from_move?: int, reconcile_qty?: ?string,
     *     reconcile_rate?: ?string, voucher_detail_id?: ?int, expense_account_id?: ?int, cost_center_id?: ?int}>  $moves
     *     qty in the stock unit, negative = out; a count gives reconcile_qty (and optionally reconcile_rate) instead
     * @return array<int, string> move index => change in stock value
     */
    public function post(Document $voucher, int $companyId, string $postingDate, array $moves): array
    {
        $company = Company::query()->findOrFail($companyId);
        $type = $voucher->docType()->name;
        $this->lock($moves);

        $ids = [];
        foreach ($moves as $i => $move) {
            $ids[$i] = DB::table('stock_ledger_entries')->insertGetId([
                'company_id' => $companyId, 'item_id' => $move['item_id'], 'warehouse_id' => $move['warehouse_id'], 'posting_date' => $postingDate,
                'voucher_type' => $type, 'voucher_id' => $voucher->getKey(), 'voucher_no' => (string) ($voucher->getAttribute('name') ?? $voucher->getKey()),
                'voucher_detail_id' => $move['voucher_detail_id'] ?? null, 'actual_qty' => $move['qty'],
                'reconcile_qty' => $move['reconcile_qty'] ?? null, 'reconcile_rate' => $move['reconcile_rate'] ?? null, 'batch_id' => $move['batch_id'] ?? null,
                'incoming_rate' => bccomp($move['qty'], '0', 6) > 0 ? ($move['incoming_rate'] ?? null) : null,
                'expense_account_id' => $move['expense_account_id'] ?? null, 'cost_center_id' => $move['cost_center_id'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Outgoing first, so a transfer's incoming side takes the value that left.
        $order = array_keys($moves);
        usort($order, fn ($a, $b) => bccomp($moves[$a]['qty'], '0', 6) <=> bccomp($moves[$b]['qty'], '0', 6));
        $values = [];
        foreach ($order as $i) {
            $move = $moves[$i];
            if (isset($move['from_move'])) {
                $out = $values[$move['from_move']];
                $rate = bccomp($move['qty'], '0', 6) ? bcdiv(bcmul($out, '-1', 3), $move['qty'], 9) : '0';
                DB::table('stock_ledger_entries')->where('id', $ids[$i])->update(['incoming_rate' => $rate]);
            }
            $this->repost($company, (int) $move['item_id'], (int) $move['warehouse_id'], $postingDate, [$type, $voucher->getKey()], $ids[$i]);
            $values[$i] = (string) DB::table('stock_ledger_entries')->where('id', $ids[$i])->value('stock_value_difference');
        }

        return $values;
    }

    /**
     * Changes the incoming rate of past receipts (landed costs, spec §6.2) and
     * recalculates everything after them. Later issues are corrected under
     * their own vouchers; the receipts' own value changes are returned for the
     * caller ($voucher) to post.
     *
     * @param  array<int, string>  $rates  stock ledger entry id => new incoming rate
     * @return array<int, string> stock ledger entry id => change in its stock value
     */
    public function revalue(Document $voucher, array $rates): array
    {
        $rows = DB::table('stock_ledger_entries')->whereIn('id', array_keys($rates))->get()->keyBy('id');
        $this->lock($rows->map(fn ($r) => ['item_id' => $r->item_id, 'warehouse_id' => $r->warehouse_id])->values()->all());
        $before = $rows->map(fn ($r) => (string) $r->stock_value_difference);

        foreach ($rates as $id => $rate) {
            DB::table('stock_ledger_entries')->where('id', $id)->update(['incoming_rate' => $rate]);
        }

        $this->skip = array_map('intval', array_keys($rates));
        try {
            $company = Company::query()->findOrFail($rows->first()->company_id);
            foreach ($rows->sortBy('posting_date')->unique(fn ($r) => $r->item_id.'-'.$r->warehouse_id) as $row) {
                $this->repost($company, (int) $row->item_id, (int) $row->warehouse_id, (string) $row->posting_date, [$voucher->docType()->name, $voucher->getKey()]);
            }
        } finally {
            $this->skip = [];
        }

        $after = DB::table('stock_ledger_entries')->whereIn('id', array_keys($rates))->pluck('stock_value_difference', 'id');

        return collect($rates)->mapWithKeys(fn ($rate, $id) => [$id => bcsub((string) $after[$id], $before[$id], 3)])->all();
    }

    /**
     * Recalculates an item's movements in a warehouse from $from on, and the other side of
     * transfers they feed, without posting corrections: the caller posts them (e.g. a repair
     * of imported history whose warehouses each had their own stock account in ERPNext).
     */
    public function recalculate(int $companyId, int $itemId, int $warehouseId, string $from): void
    {
        $this->lock([['item_id' => $itemId, 'warehouse_id' => $warehouseId]]);
        $this->corrects = false;
        try {
            $this->repost(Company::query()->findOrFail($companyId), $itemId, $warehouseId, $from, ['', 0]);
        } finally {
            $this->corrects = true;
        }
    }

    /** Marks the voucher's movements cancelled and recalculates what came after. */
    public function cancel(Document $voucher): void
    {
        $type = $voucher->docType()->name;
        $rows = DB::table('stock_ledger_entries')->where(['voucher_type' => $type, 'voucher_id' => $voucher->getKey(), 'is_cancelled' => false])->get();
        if ($rows->isEmpty()) {
            return;
        }

        $this->lock($rows->map(fn ($r) => ['item_id' => $r->item_id, 'warehouse_id' => $r->warehouse_id])->all());
        DB::table('stock_ledger_entries')->whereIn('id', $rows->pluck('id'))->update(['is_cancelled' => true, 'updated_at' => now()]);

        $company = Company::query()->findOrFail($rows->first()->company_id);
        foreach ($rows->unique(fn ($r) => $r->item_id.'-'.$r->warehouse_id) as $row) {
            $this->repost($company, (int) $row->item_id, (int) $row->warehouse_id, (string) $row->posting_date, [$type, $voucher->getKey()]);
        }
    }

    /** @param  list<array{item_id: int, warehouse_id: int}>  $pairs */
    private function lock(array $pairs): void
    {
        $pairs = collect($pairs)->map(fn ($p) => [(int) $p['item_id'], (int) $p['warehouse_id']])->unique(fn ($p) => implode('-', $p))->sort()->values();
        foreach ($pairs as [$item, $warehouse]) {
            DB::table('bins')->insertOrIgnore(['item_id' => $item, 'warehouse_id' => $warehouse, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($pairs as [$item, $warehouse]) {
            DB::table('bins')->where(['item_id' => $item, 'warehouse_id' => $warehouse])->lockForUpdate()->first();
        }
    }

    /**
     * Recalculates an item's movements in a warehouse from $from on.
     *
     * @param  array{0: string, 1: int}  $current  the voucher being posted or cancelled (its own values are not corrected afterwards)
     */
    private function repost(Company $company, int $itemId, int $warehouseId, string $from, array $current, ?int $newId = null, int $depth = 0): void
    {
        $item = DB::table('items')->find($itemId);
        $method = $item->valuation_method ?: $company->stock_valuation_method ?: 'FIFO';
        $base = fn () => DB::table('stock_ledger_entries')->where(['item_id' => $itemId, 'warehouse_id' => $warehouseId, 'is_cancelled' => false]);

        $previous = $base()->where('posting_date', '<', $from)->orderByDesc('posting_date')->orderByDesc('id')->first();
        $state = $previous
            ? ['qty' => (string) $previous->qty_after_transaction, 'value' => (string) $previous->stock_value, 'rate' => (string) $previous->valuation_rate, 'queue' => json_decode($previous->stock_queue ?? '[]', true) ?: []]
            : ['qty' => '0', 'value' => '0.000', 'rate' => '0', 'queue' => []];

        $cascade = [];
        foreach ($base()->where('posting_date', '>=', $from)->orderBy('posting_date')->orderBy('id')->get() as $row) {
            $qty = (string) $row->actual_qty;
            $incoming = $row->incoming_rate !== null ? (string) $row->incoming_rate : null;

            if (bccomp($qty, '0', 6) < 0 && $row->id === $newId && bccomp($state['rate'], '0', 9) === 0 && bccomp($state['qty'], '0', 6) <= 0) {
                throw ValidationException::withMessages(['items' => __(':item has no stock or cost in :warehouse on :date, so it can\'t be taken out. Receive it first, with its rate.', [
                    'item' => $item->name.' · '.$item->item_name, 'warehouse' => DB::table('warehouses')->where('id', $warehouseId)->value('warehouse_name'), 'date' => $row->posting_date,
                ])]);
            }

            if ($row->reconcile_qty !== null) {
                // A count: the quantity (and value) on this date are what was counted, whatever came before.
                $target = (string) $row->reconcile_qty;
                $rate = $row->reconcile_rate !== null ? (string) $row->reconcile_rate : $state['rate'];
                if (bccomp($target, '0', 6) > 0 && bccomp($rate, '0', 9) === 0) {
                    throw ValidationException::withMessages(['items' => __(':item has no cost in :warehouse yet. Enter its valuation rate in the count.', [
                        'item' => $item->name.' · '.$item->item_name, 'warehouse' => DB::table('warehouses')->where('id', $warehouseId)->value('warehouse_name'),
                    ])]);
                }
                $qty = bcsub($target, $state['qty'], 6);
                $value = Valuation::round(bcmul($target, $rate, 9));
                $new = ['qty' => bcadd($target, '0', 6), 'value' => $value, 'rate' => $rate, 'queue' => bccomp($target, '0', 6) > 0 ? [[bcadd($target, '0', 6), $rate]] : []];
                DB::table('stock_ledger_entries')->where('id', $row->id)->update(['actual_qty' => $qty]);
            } else {
                $new = Valuation::apply($method, $state, $qty, $incoming);
            }
            $difference = bcsub($new['value'], $state['value'], 3);

            if (! $company->allow_negative_stock && ! self::$allowNegative && bccomp($new['qty'], bcmul(self::EPSILON, '-1', 6), 6) < 0) {
                $uom = DB::table('uoms')->where('id', $item->stock_uom_id)->value('uom_name');
                throw ValidationException::withMessages(['items' => __('This would take :item in :warehouse to :qty :uom on :date (after :voucher). Stock can\'t go below zero in this company; receive it first, or date this entry later.', [
                    'item' => $item->name.' · '.$item->item_name, 'warehouse' => DB::table('warehouses')->where('id', $warehouseId)->value('warehouse_name'),
                    'qty' => rtrim(rtrim($new['qty'], '0'), '.'), 'uom' => $uom, 'date' => $row->posting_date, 'voucher' => $row->voucher_no,
                ])]);
            }

            $oldDifference = (string) $row->stock_value_difference;
            DB::table('stock_ledger_entries')->where('id', $row->id)->update([
                'qty_after_transaction' => $new['qty'], 'valuation_rate' => $new['rate'], 'stock_value' => $new['value'],
                'stock_value_difference' => $difference, 'stock_queue' => json_encode($new['queue']),
            ]);

            $isCurrent = $row->voucher_type === $current[0] && (int) $row->voucher_id === (int) $current[1];
            $changed = bccomp($oldDifference, $difference, 3) !== 0;
            if (! $isCurrent && $changed && $row->id !== $newId && ! in_array((int) $row->id, $this->skip, true)) {
                $this->correct($row, bcsub($difference, $oldDifference, 3), $company);

                // The other side of a transfer received this value: recalculate it too.
                // Rows imported from ERPNext carry no row link: there, the other side is the same item and quantity.
                $other = DB::table('stock_ledger_entries')->where(['voucher_type' => $row->voucher_type, 'voucher_id' => $row->voucher_id, 'is_cancelled' => false])
                    ->when($row->voucher_detail_id, fn ($q) => $q->where('voucher_detail_id', $row->voucher_detail_id),
                        fn ($q) => $q->whereNull('voucher_detail_id')->where('item_id', $row->item_id)->where('actual_qty', bcmul($qty, '-1', 6)))
                    // Goods of a delivery that came back: the same item (a set has several), and only a part of what left.
                    ->when($row->expense_account_id, fn ($q) => $q->where('item_id', $row->item_id))
                    ->where('id', '<>', $row->id)->where('actual_qty', '>', 0)->orderBy('id')->first();
                if ($other && bccomp($qty, '0', 6) < 0) {
                    DB::table('stock_ledger_entries')->where('id', $other->id)->update(['incoming_rate' => bcdiv(bcmul($difference, '-1', 3), $row->expense_account_id ? ltrim($qty, '-') : (string) $other->actual_qty, 9)]);
                    $cascade[] = [(int) $other->item_id, (int) $other->warehouse_id, (string) $other->posting_date];
                }
            }

            $state = $new;
        }

        DB::table('bins')->where(['item_id' => $itemId, 'warehouse_id' => $warehouseId])->update([
            'actual_qty' => $state['qty'], 'valuation_rate' => $state['rate'], 'stock_value' => $state['value'], 'updated_at' => now(),
        ]);

        foreach ($cascade as [$i, $w, $d]) {
            if ($depth < 10) {
                $this->lock([['item_id' => $i, 'warehouse_id' => $w]]);
                $this->repost($company, $i, $w, $d, $current, null, $depth + 1);
            }
        }
    }

    /** A later voucher's stock value changed by $delta: post the correction under that voucher. */
    private function correct(object $row, string $delta, Company $company): void
    {
        $stockAccount = StockAccounts::of($company, (int) $row->warehouse_id);
        $other = $row->expense_account_id ? (int) $row->expense_account_id : $this->transferAccount($row, $company);
        if (! $this->corrects || ! $stockAccount || ! $other || $other === $stockAccount) {
            return; // a transfer between warehouses on the same stock account, or its receiving side (the sending side posts the move)
        }

        $voucher = DocType::named($row->voucher_type)->newDocumentQuery()->findOrFail($row->voucher_id);
        $amount = ltrim($delta, '-');
        $up = bccomp($delta, '0', 3) > 0;
        $remark = __('Stock value recalculated after an earlier-dated entry (:amount)', ['amount' => Money::format($delta, 3)]);

        $this->ledger->post($voucher, $company->id, (string) $row->posting_date, [
            ['account_id' => $stockAccount, 'debit' => $up ? $amount : '0', 'credit' => $up ? '0' : $amount, 'cost_center_id' => $row->cost_center_id, 'remarks' => $remark, 'voucher_detail_id' => $row->voucher_detail_id],
            ['account_id' => $other, 'debit' => $up ? '0' : $amount, 'credit' => $up ? $amount : '0', 'cost_center_id' => $row->cost_center_id, 'remarks' => $remark, 'voucher_detail_id' => $row->voucher_detail_id],
        ], auth()->user());
    }

    /**
     * For the sending side of a transfer: the receiving warehouse's stock account, whose
     * value changes by the same amount. Null for the receiving side and anything else.
     */
    private function transferAccount(object $row, Company $company): ?int
    {
        if (bccomp((string) $row->actual_qty, '0', 6) >= 0 || ! $row->voucher_detail_id) {
            return null;
        }
        $to = DB::table('stock_ledger_entries')->where(['voucher_type' => $row->voucher_type, 'voucher_id' => $row->voucher_id, 'voucher_detail_id' => $row->voucher_detail_id, 'is_cancelled' => false])
            ->where('actual_qty', '>', 0)->value('warehouse_id');

        return $to ? StockAccounts::of($company, (int) $to) : null;
    }
}
