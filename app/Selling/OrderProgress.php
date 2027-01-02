<?php

namespace App\Selling;

use App\Inventory\Bundles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How far a submitted sales order is: what left, what was invoiced, and what the next step can take (spec §6.3).
 * Shares are by value, so half the money of an order is half of it, whatever its units.
 */
final class OrderProgress
{
    /** @param  Collection<int, object>  $rows  the order's lines, with "stocked": whether they are delivered */
    private function __construct(public readonly Collection $rows) {}

    public static function of(int $orderId): self
    {
        return new self(DB::table('sales_order_items as r')->join('items as i', 'i.id', '=', 'r.item_id')->where(['r.parent_type' => 'sales_order', 'r.parent_id' => $orderId])->orderBy('r.idx')
            ->get(['r.*', 'i.is_stock_item'])->each(fn ($r) => $r->stocked = $r->is_stock_item || Bundles::is((int) $r->item_id)));
    }

    /** Goods are delivered: what keeps stock, and a set of such things. */
    public static function isGoods(int $itemId): bool
    {
        return DB::table('items')->where('id', $itemId)->value('is_stock_item') || Bundles::is($itemId);
    }

    /** What still has to leave, in the line's unit. */
    public static function toDeliver(object $row): string
    {
        return $row->stocked ? self::notNegative(bcsub((string) $row->qty, (string) $row->delivered_qty, 6)) : '0';
    }

    /** What an invoice made before the delivery takes: neither delivered nor invoiced. */
    public static function ahead(object $row): string
    {
        $done = $row->stocked && bccomp((string) $row->delivered_qty, (string) $row->billed_qty, 6) > 0 ? $row->delivered_qty : $row->billed_qty;

        return self::notNegative(bcsub((string) $row->qty, (string) $done, 6));
    }

    /** What left and was not invoiced. */
    public static function toInvoice(object $row): string
    {
        return $row->stocked ? self::notNegative(bcsub((string) $row->delivered_qty, (string) $row->billed_qty, 6)) : '0';
    }

    /** @param  callable(object): string  $quantity */
    public function any(callable $quantity): bool
    {
        return $this->rows->contains(fn ($r) => bccomp($quantity($r), '0', 6) > 0);
    }

    /**
     * The value of what was done, out of what can be, in the document's total; whole percents, 100 only when all of it is.
     *
     * @return array{percent: int, amount: string, of: string}
     */
    public function share(string $column, string $total): array
    {
        $rows = $column === 'delivered_qty' ? $this->rows->where('stocked', true) : $this->rows;
        $sum = fn (Collection $all, callable $of) => $all->reduce(fn (string $s, $r) => bcadd($s, $of($r), 9), '0');
        $value = fn ($r) => (string) ($r->net_amount ?? '0') ?: '0';
        $part = fn ($r) => bccomp((string) $r->qty, '0', 6) > 0 ? bcdiv((string) $r->{$column}, (string) $r->qty, 12) : '0';
        $all = $sum($this->rows, $value);
        $of = $sum($rows, $value);
        $done = $sum($rows, fn ($r) => bcmul($value($r), $part($r), 9));
        $inTotal = fn (string $v) => bccomp($all, '0', 9) > 0 ? bcadd(bcdiv(bcmul($total, $v, 12), $all, 12), '0.0005', 3) : '0.000';
        $complete = $rows->every(fn ($r) => bccomp((string) $r->{$column}, (string) $r->qty, 6) >= 0);
        // Goods worth nothing (all free) are counted by quantity.
        $share = bccomp($of, '0', 9) > 0 ? bcdiv($done, $of, 12)
            : (bccomp($qty = $sum($rows, fn ($r) => (string) $r->qty), '0', 9) > 0 ? bcdiv($sum($rows, fn ($r) => (string) $r->{$column}), $qty, 12) : '1');

        return ['percent' => self::percent($share, $complete), 'amount' => $inTotal($done), 'of' => $inTotal($of)];
    }

    /** 99.6% isn't all of it, and 0.2% isn't nothing. */
    public static function percent(string $share, bool $complete): int
    {
        return $complete ? 100 : max(bccomp($share, '0', 9) > 0 ? 1 : 0, min(99, (int) bcmul($share, '100', 0)));
    }

    private static function notNegative(string $value): string
    {
        return bccomp($value, '0', 6) > 0 ? $value : '0';
    }
}
