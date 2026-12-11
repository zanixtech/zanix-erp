<?php

namespace App\Inventory;

/**
 * One step of stock valuation (spec §6.2: FIFO or moving average, chosen per
 * company, overridable per item). The state is the quantity, value, rate and
 * (for FIFO) the queue of [qty, rate] batches after the previous movement.
 * Values are kept exact to 3 decimals; when the quantity reaches zero, so does
 * the value, so no rounding dust is left behind.
 */
final class Valuation
{
    /**
     * @param  array{qty: string, value: string, rate: string, queue: list<array{0: string, 1: string}>}  $state
     * @return array{qty: string, value: string, rate: string, queue: list<array{0: string, 1: string}>}
     */
    public static function apply(string $method, array $state, string $qty, ?string $incomingRate): array
    {
        return $method === 'Moving Average'
            ? self::movingAverage($state, $qty, $incomingRate)
            : self::fifo($state, $qty, $incomingRate);
    }

    private static function movingAverage(array $s, string $qty, ?string $in): array
    {
        $newQty = bcadd($s['qty'], $qty, 6);

        if (bccomp($qty, '0', 6) > 0) {
            $rate = $in ?? $s['rate'];
            $value = self::round(bcadd($s['value'], bcmul($qty, $rate, 9), 9));
            if (bccomp($newQty, '0', 6) <= 0) {
                $value = self::round(bcmul($newQty, $rate, 9));
            }

            return ['qty' => $newQty, 'value' => $value, 'rate' => bccomp($newQty, '0', 6) > 0 ? bcdiv($value, $newQty, 9) : $rate, 'queue' => []];
        }

        $value = bccomp($newQty, '0', 6) === 0 ? '0.000' : self::round(bcadd($s['value'], bcmul($qty, $s['rate'], 9), 9));

        return ['qty' => $newQty, 'value' => $value, 'rate' => $s['rate'], 'queue' => []];
    }

    private static function fifo(array $s, string $qty, ?string $in): array
    {
        $queue = $s['queue'];
        $lastRate = $s['rate'];
        // A queue that doesn't add up to the stock (e.g. brought over from ERPNext's batch-wise or moving-average
        // valuation, which keeps none) starts as one lot of what is there at its average cost.
        if (bccomp(array_reduce($queue, fn (string $sum, array $b) => bcadd($sum, $b[0], 6), '0'), $s['qty'], 6) !== 0) {
            $queue = bccomp($s['qty'], '0', 6) === 0 ? []
                : [[bcadd($s['qty'], '0', 6), bccomp($s['qty'], '0', 6) > 0 ? bcdiv($s['value'], $s['qty'], 9) : $s['rate']]];
        }

        if (bccomp($qty, '0', 6) > 0) {
            $rate = $in ?? $lastRate;
            $left = $qty;
            // Stock that went below zero is made up first.
            if ($queue && bccomp($queue[0][0], '0', 6) < 0) {
                $short = bcmul($queue[0][0], '-1', 6);
                if (bccomp($left, $short, 6) >= 0) {
                    array_shift($queue);
                    $left = bcsub($left, $short, 6);
                } else {
                    $queue[0][0] = bcadd($queue[0][0], $left, 6);
                    $left = '0';
                }
            }
            if (bccomp($left, '0', 6) > 0) {
                $last = array_key_last($queue);
                if ($last !== null && bccomp($queue[$last][1], $rate, 9) === 0 && bccomp($queue[$last][0], '0', 6) > 0) {
                    $queue[$last][0] = bcadd($queue[$last][0], $left, 6);
                } else {
                    $queue[] = [$left, $rate];
                }
            }
            $lastRate = $rate;
        } else {
            $need = bcmul($qty, '-1', 6);
            while (bccomp($need, '0', 6) > 0 && $queue && bccomp($queue[0][0], '0', 6) > 0) {
                $take = bccomp($queue[0][0], $need, 6) <= 0 ? $queue[0][0] : $need;
                $lastRate = $queue[0][1];
                $queue[0][0] = bcsub($queue[0][0], $take, 6);
                $need = bcsub($need, $take, 6);
                if (bccomp($queue[0][0], '0', 6) === 0) {
                    array_shift($queue);
                }
            }
            if (bccomp($need, '0', 6) > 0) { // below zero, at the last known rate
                if ($queue && bccomp($queue[0][0], '0', 6) < 0) {
                    $queue[0][0] = bcsub($queue[0][0], $need, 6);
                } else {
                    $queue = [[bcmul($need, '-1', 6), $lastRate]];
                }
            }
        }

        $newQty = array_reduce($queue, fn (string $sum, array $b) => bcadd($sum, $b[0], 6), '0');
        $value = self::round(array_reduce($queue, fn (string $sum, array $b) => bcadd($sum, bcmul($b[0], $b[1], 9), 9), '0'));

        return ['qty' => $newQty, 'value' => $value, 'rate' => bccomp($newQty, '0', 6) > 0 ? bcdiv($value, $newQty, 9) : $lastRate, 'queue' => $queue];
    }

    /** Half up to 3 decimals, on strings. */
    public static function round(string $value): string
    {
        $sign = str_starts_with($value, '-') ? '-' : '';

        return bcadd($value, $sign.'0.0005', 3);
    }
}
