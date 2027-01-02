<?php

namespace App\Selling;

use Illuminate\Support\Facades\DB;

/**
 * Where a return's money goes (spec §6.3): off what its invoice still owes, paid back now, or kept as credit.
 * A refund lowers the invoice's debt first and pays back the rest; "cash first" pays back up to what was paid on
 * the invoice, and only the rest lowers the debt (Aga, 2027-01-02: staff choose).
 */
final class ReturnSettlement
{
    /**
     * @param  string  $total  what comes back, in the return's currency
     * @param  object|null  $invoice  the invoice as it stands now; null for a return without a receipt
     * @param  int|null  $returnId  the return itself, which isn't one of the earlier ones once it is being submitted
     * @return array{applied: string, refunded: string}
     */
    public static function split(string $total, ?string $mode, bool $cashFirst, ?object $invoice, ?int $returnId = null): array
    {
        $owed = $invoice ? self::positive((string) $invoice->outstanding_amount) : '0.000';
        if ($mode !== 'Refund') {
            return ['applied' => $mode === 'Credit on account' ? self::least($total, $owed) : '0.000', 'refunded' => '0.000'];
        }
        if (! $cashFirst || ! $invoice) {
            $applied = self::least($total, $owed);

            return ['applied' => $applied, 'refunded' => bcsub($total, $applied, 3)];
        }
        $refunded = self::least($total, self::paid($invoice, $returnId));

        return ['applied' => self::least(bcsub($total, $refunded, 3), $owed), 'refunded' => $refunded];
    }

    /** What was paid on a sales invoice and not given back (or kept as credit) by earlier returns. */
    public static function paid(object $invoice, ?int $returnId = null): string
    {
        $returned = (string) DB::table('sales_returns')->where(['return_against_id' => $invoice->id, 'docstatus' => 1])->when($returnId, fn ($q) => $q->where('id', '!=', $returnId))->sum('grand_total');
        $discounts = (string) DB::table('invoice_discounts')->where(['sales_invoice_id' => $invoice->id, 'docstatus' => 1])->sum('amount');
        $settled = bcsub(bcsub((string) $invoice->grand_total, (string) ($invoice->withholding_amount ?? '0') ?: '0', 3), (string) $invoice->outstanding_amount, 3);

        return self::positive(bcsub(bcsub($settled, $returned, 3), $discounts, 3));
    }

    private static function least(string $a, string $b): string
    {
        return self::positive(bccomp($a, $b, 3) < 0 ? $a : $b);
    }

    private static function positive(string $amount): string
    {
        return bccomp($amount, '0', 3) > 0 ? bcadd($amount, '0', 3) : '0.000';
    }
}
