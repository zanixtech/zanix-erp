<?php

namespace App\ErpNext;

use App\Accounting\GeneralLedger;
use App\Inventory\StockLedger;
use App\Models\DocType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stock movements that came over from ERPNext with no value: ERPNext moved the
 * goods and posted their value to the stock account, but left its stock ledger
 * row at 0 ("recalculate rate", a repost it never finished), e.g. NLD's purchase
 * return ACC-PINV-2026-00006. Every later movement of that item and warehouse
 * then carried the wrong cost.
 *
 * The repair recalculates those movements and posts each later document's
 * change under that document, to the stock account the document itself used in
 * ERPNext (each warehouse had its own) against its own cost account; a transfer's
 * change moves between its two stock accounts. It refuses, changing nothing, when
 * the damaged movement's new value doesn't come out at what ERPNext posted for it.
 */
final class StockRepair
{
    /** @var array<int, true> */
    private array $stockAccounts = [];

    public function __construct(private readonly StockLedger $stock, private readonly GeneralLedger $ledger) {}

    /**
     * Run inside a transaction: the caller commits or rolls back.
     *
     * @return array{damaged: list<string>, lines: list<array{voucher: string, account: string, debit: string, credit: string}>}
     */
    public function run(?User $user = null): array
    {
        $this->stockAccounts = array_fill_keys(DB::table('accounts')->where('account_type', 'Stock')->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
        $damaged = $this->damaged();
        if ($damaged->isEmpty()) {
            return ['damaged' => [], 'lines' => []];
        }

        $before = DB::table('stock_ledger_entries')->where('is_cancelled', false)->pluck('stock_value_difference', 'id')->map(fn ($v) => (string) $v);
        foreach ($damaged->unique(fn ($r) => $r->item_id.'-'.$r->warehouse_id)->sortBy('posting_date') as $row) {
            $this->stock->recalculate((int) $row->company_id, (int) $row->item_id, (int) $row->warehouse_id, (string) $row->posting_date);
        }

        $own = $damaged->map(fn ($r) => $r->voucher_type.'#'.$r->voucher_id)->unique()->all();
        foreach ($own as $key) {
            [$type, $id] = explode('#', $key);
            if (bccomp($this->stockGl($type, (int) $id), $this->stockValue($type, (int) $id), 3) !== 0) {
                throw new RuntimeException(sprintf('%s: recalculated, its stock value is %s but ERPNext posted %s to the stock account. Repair it by hand.',
                    $this->name($type, (int) $id), $this->stockValue($type, (int) $id), $this->stockGl($type, (int) $id)));
            }
        }

        // What every later movement's value changed by, by document.
        $changes = [];
        foreach (DB::table('stock_ledger_entries')->where('is_cancelled', false)->whereIn('id', $before->keys())->orderBy('id')->get() as $row) {
            $delta = bcsub((string) $row->stock_value_difference, $before[$row->id], 3);
            if (bccomp($delta, '0', 3) !== 0 && ! in_array($row->voucher_type.'#'.$row->voucher_id, $own, true)) {
                $changes[$row->voucher_type.'#'.$row->voucher_id][] = [$row, $delta];
            }
        }

        $report = [];
        foreach ($changes as $key => $rows) {
            [$type, $id] = explode('#', $key);
            $lines = $this->corrections($type, (int) $id, $rows);
            if (! $lines) {
                continue;
            }
            $this->ledger->post(DocType::named($type)->newDocumentQuery()->findOrFail($id), (int) $rows[0][0]->company_id, (string) $rows[0][0]->posting_date, $lines, $user);
            foreach ($lines as $line) {
                $report[] = ['voucher' => $this->name($type, (int) $id), 'account' => (string) DB::table('accounts')->where('id', $line['account_id'])->value('account_name'),
                    'debit' => $line['debit'], 'credit' => $line['credit']];
            }
        }

        // Every document touched now has the stock value it posted.
        foreach (array_unique([...$own, ...array_keys($changes)]) as $key) {
            [$type, $id] = explode('#', $key);
            if (bccomp($this->stockGl($type, (int) $id), $this->stockValue($type, (int) $id), 3) !== 0) {
                throw new RuntimeException(sprintf('%s: its stock accounts (%s) still differ from its stock value (%s) after the repair. Nothing was changed.',
                    $this->name($type, (int) $id), $this->stockGl($type, (int) $id), $this->stockValue($type, (int) $id)));
            }
        }

        $names = [];
        foreach ($own as $key) {
            [$type, $id] = explode('#', $key);
            $names[] = $this->name($type, (int) $id);
        }

        return ['damaged' => $names, 'lines' => $report];
    }

    /** Movements of goods with no value whose document posted a value to the stock accounts. */
    private function damaged()
    {
        return DB::table('stock_ledger_entries')->where('is_cancelled', false)->whereNull('reconcile_qty')
            ->where('actual_qty', '<>', 0)->where('stock_value_difference', 0)->orderBy('posting_date')->orderBy('id')->get()
            ->filter(fn ($r) => bccomp($this->stockGl($r->voucher_type, (int) $r->voucher_id), $this->stockValue($r->voucher_type, (int) $r->voucher_id), 3) !== 0)
            ->values();
    }

    /**
     * The correcting lines for one document: each changed movement on the stock account the
     * document used for that direction, against its cost account (a transfer: its other side).
     *
     * @param  list<array{0: object, 1: string}>  $rows
     */
    private function corrections(string $type, int $id, array $rows): array
    {
        $gl = DB::table('gl_entries')->where(['voucher_type' => $type, 'voucher_id' => $id, 'is_cancelled' => false])->get()
            ->filter(fn ($g) => isset($this->stockAccounts[(int) $g->account_id]));
        $remark = __('Stock value recalculated: an earlier ERPNext movement of this item had come over with no value');

        // A transfer inside one stock account posted nothing in ERPNext, and its two sides still cancel out.
        $net = array_reduce($rows, fn (string $sum, array $r) => bcadd($sum, $r[1], 3), '0');
        if ($gl->isEmpty() && bccomp($net, '0', 3) === 0) {
            return [];
        }

        $lines = [];
        foreach ($rows as [$row, $delta]) {
            // One stock account (a sale, a count ...): that one. A transfer between two: the one it took from, or put into.
            $out = bccomp((string) $row->actual_qty, '0', 6) < 0;
            $accounts = $gl->pluck('account_id')->unique()->values();
            if ($accounts->count() > 1) {
                $accounts = $gl->filter(fn ($g) => bccomp((string) ($out ? $g->credit : $g->debit), '0', 3) > 0)->pluck('account_id')->unique()->values();
            }
            if ($accounts->count() !== 1) {
                throw new RuntimeException(sprintf('%s: can\'t tell which stock account its %s movement used (%d found). Repair it by hand.', $this->name($type, $id), $out ? 'outgoing' : 'incoming', $accounts->count()));
            }
            $lines[] = $this->line((int) $accounts[0], $delta, $row, $remark);
        }

        // A transfer's two sides cancel out between its stock accounts; anything else is against the movements' cost accounts.
        if (bccomp($net, '0', 3) !== 0) {
            foreach ($rows as [$row, $delta]) {
                if (! $row->expense_account_id) {
                    throw new RuntimeException(sprintf('%s: its movement has no cost account to post the change of %s against. Repair it by hand.', $this->name($type, $id), $delta));
                }
                $lines[] = $this->line((int) $row->expense_account_id, bcmul($delta, '-1', 3), $row, $remark);
            }
        }

        // Same account debited and credited (a transfer within one stock account): nothing to post.
        $byAccount = [];
        foreach ($lines as $line) {
            $byAccount[$line['account_id']] = bcadd($byAccount[$line['account_id']] ?? '0', bcsub($line['debit'], $line['credit'], 3), 3);
        }

        return array_values(array_filter($lines, fn ($line) => bccomp($byAccount[$line['account_id']], '0', 3) !== 0));
    }

    private function line(int $account, string $delta, object $row, string $remark): array
    {
        $up = bccomp($delta, '0', 3) > 0;

        return ['account_id' => $account, 'debit' => $up ? ltrim($delta, '-') : '0', 'credit' => $up ? '0' : ltrim($delta, '-'),
            'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->voucher_detail_id, 'remarks' => $remark];
    }

    private function stockGl(string $type, int $id): string
    {
        return (string) (DB::table('gl_entries')->where(['voucher_type' => $type, 'voucher_id' => $id, 'is_cancelled' => false])
            ->whereIn('account_id', array_keys($this->stockAccounts))->selectRaw('coalesce(sum(debit) - sum(credit), 0) as b')->value('b') ?? '0');
    }

    private function stockValue(string $type, int $id): string
    {
        return (string) DB::table('stock_ledger_entries')->where(['voucher_type' => $type, 'voucher_id' => $id, 'is_cancelled' => false])->sum('stock_value_difference');
    }

    private function name(string $type, int $id): string
    {
        return (string) (DB::table('stock_ledger_entries')->where(['voucher_type' => $type, 'voucher_id' => $id])->value('voucher_no') ?? $type.' #'.$id);
    }
}
