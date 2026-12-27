<?php

namespace App\Pos;

use App\Billing\PlanLimits;
use App\Models\User;
use App\Notices\Notice;
use App\Selling\Approvals;
use Illuminate\Support\Facades\DB;

/**
 * Offline till sales that couldn't be recorded (spec §6.4: never lost): who
 * reviews them, what each one sold, Retry once the reason is fixed, and Mark
 * resolved when the sale was recorded some other way.
 */
final class HeldSales
{
    public static function canReview(mixed $user): bool
    {
        return $user instanceof User && app(PlanLimits::class)->allowsModule('pos') && app(Approvals::class)->canApprove($user);
    }

    /** How many sales wait for a look: held offline sales, and recorded ones flagged for review. */
    public static function waiting(): int
    {
        $held = DB::table('pos_offline_holds')->whereNull('resolved_at')->count();
        $flagged = DB::table('sales_invoices')->whereNotNull('pos_review')->whereNull('pos_reviewed_at')->where('docstatus', 1)->count();

        return $held + $flagged;
    }

    /** What the till sold, e.g. "2 × Kettle, 1 × Fan". */
    public static function describe(HeldSale $sale): string
    {
        return collect(json_decode($sale->payload, true)['lines'] ?? [])
            ->map(fn ($l) => rtrim(rtrim(bcadd((string) $l['qty'], '0', 6), '0'), '.').(empty($l['uom_id']) ? '' : ' '.DB::table('uoms')->where('id', $l['uom_id'])->value('uom_name')).' × '.(DB::table('items')->where('id', $l['item_id'])->value('item_name') ?? '#'.$l['item_id']))
            ->join(', ');
    }

    public static function cash(HeldSale $sale): ?string
    {
        return json_decode($sale->payload, true)['cash'] ?? null;
    }

    /** The shift's name and cashier, e.g. "POS-SHIFT-0003 · Rebin". */
    public static function shift(HeldSale $sale): string
    {
        $shift = DB::table('pos_shifts')->where('id', $sale->pos_shift_id)->first(['name', 'cashier']);

        return $shift ? $shift->name.' · '.$shift->cashier : '#'.$sale->pos_shift_id;
    }

    /** Sends the sale through again; if it is still refused, it is held again with the new reason. */
    public static function retry(HeldSale $sale): Notice
    {
        $shift = DB::table('pos_shifts')->find($sale->pos_shift_id);
        DB::table('pos_offline_holds')->where('id', $sale->id)->delete();
        $result = app(PosSales::class)->syncOffline($shift, json_decode($sale->payload, true));

        return $result['status'] === 'done'
            ? Notice::success(__('Recorded as :name.', ['name' => $result['name']]))
            : Notice::danger(__('Still held: :error', ['error' => $result['error']]));
    }

    public static function resolve(HeldSale $sale, User $by): void
    {
        DB::table('pos_offline_holds')->where('id', $sale->id)->update(['resolved_at' => now(), 'resolved_by' => $by->name]);
    }
}
