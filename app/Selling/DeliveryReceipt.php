<?php

namespace App\Selling;

use App\Accounting\GeneralLedger;
use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\Inventory\BatchSerial;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The customer received a delivery (Aga, 2027-01-02): who took the goods, and what they didn't take. That goes back to
 * the warehouse it left, at the cost it left at, stays to be delivered on its order and isn't invoiced.
 */
final class DeliveryReceipt
{
    public function __construct(private readonly StockOut $stock, private readonly GeneralLedger $ledger, private readonly SellingChain $chain, private readonly AuditTrail $audit) {}

    /**
     * @param  array<string, mixed>  $answers  name; took: all or part; back: the lines that came back, as JSON, line id => {qty, serials}
     */
    public function confirm(Document $note, User $user, array $answers): Document
    {
        // Two people confirming at once: the second one finds it confirmed.
        $now = DB::table('delivery_notes')->where('id', $note->getKey())->lockForUpdate()->first(['docstatus', 'received_on']);
        if ((int) $now->docstatus !== 1 || $now->received_on) {
            throw ValidationException::withMessages(['received_on' => __('Someone else has just changed this delivery. Open it again to see it as it is now.')]);
        }
        $name = trim((string) ($answers['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['data.name' => __('Type who received it first.')]);
        }
        $date = max(now()->toDateString(), $note->posting_date->toDateString());
        if (($answers['took'] ?? 'all') === 'part') {
            $this->bringBack($note, $user, $this->cameBack($note, (string) ($answers['back'] ?? '')), $date);
        }

        $before = $note->attributesToArray();
        DB::table('delivery_notes')->where('id', $note->getKey())->update(['received_by' => $name, 'received_on' => $date, 'updated_at' => now()]);
        $note->refresh();
        if ($changes = $this->audit->diff($note->docType(), $before, $note->attributesToArray())) {
            $this->audit->record($note, Activity::Updated, $user, $changes);
        }

        return $note;
    }

    /**
     * What came back of each line, checked.
     *
     * @return Collection<int, object> the lines, each with "back" and "backSerials"
     */
    private function cameBack(Document $note, string $json): Collection
    {
        $wrong = fn (string $message) => throw ValidationException::withMessages(['data.back' => $message]);
        $typed = json_decode($json, true);
        $typed = is_array($typed) ? $typed : [];
        $rows = DB::table('delivery_note_items as r')->join('items as i', 'i.id', '=', 'r.item_id')->leftJoin('uoms as u', 'u.id', '=', 'r.uom_id')
            ->where(['r.parent_type' => 'delivery_note', 'r.parent_id' => $note->getKey()])->orderBy('r.idx')
            ->lock('for update of "r"')->get(['r.*', 'i.has_serial_no', 'u.uom_name', 'u.must_be_whole_number']);
        if ($rows->contains(fn ($r) => bccomp((string) $r->billed_qty, '0', 6) > 0)) {
            $wrong(__('This delivery is already invoiced, so use a sales return for what came back.'));
        }

        foreach ($rows as $row) {
            $answer = is_array($typed[$row->id] ?? null) ? $typed[$row->id] : [];
            $qty = filled($answer['qty'] ?? null) ? $answer['qty'] : '0';
            if (! is_scalar($qty) || ! Decimal::is($qty) || bccomp((string) $qty, '0', 6) < 0) {
                $wrong(__('Type how many came back of :item as a number.', ['item' => $row->item_name]));
            }
            $row->back = bcadd((string) $qty, '0', 6);
            if (bccomp($row->back, (string) $row->qty, 6) > 0) {
                $wrong(__('Only :count of :item went out.', ['count' => SalesInvoiceScreen::plain((string) $row->qty), 'item' => $row->item_name]));
            }
            if ($row->must_be_whole_number && bccomp($row->back, bcadd($row->back, '0', 0), 6) !== 0) {
                $wrong(__(':item is counted in whole numbers (:uom).', ['item' => $row->item_name, 'uom' => $row->uom_name]));
            }
            $row->backSerials = [];
            if ($row->has_serial_no && bccomp($row->back, '0', 6) > 0) {
                $row->backSerials = array_values(array_unique(BatchSerial::parse(is_string($answer['serials'] ?? null) ? $answer['serials'] : '')));
                $needed = bcmul($row->back, (string) ($row->conversion_factor ?: '1'), 6);
                if (bccomp((string) count($row->backSerials), $needed, 6) !== 0) {
                    $wrong(__('Choose the serial numbers of :item that came back.', ['item' => $row->item_name]));
                }
                if ($strange = array_diff($row->backSerials, BatchSerial::parse($row->serial_nos))) {
                    $wrong(__('The serial number :serial of :item did not go out with this delivery.', ['serial' => reset($strange), 'item' => $row->item_name]));
                }
            }
        }
        $back = $rows->filter(fn ($r) => bccomp($r->back, '0', 6) > 0);
        if ($back->isEmpty()) {
            $wrong(__('Type how many came back.'));
        }
        if ($rows->every(fn ($r) => bccomp($r->back, (string) $r->qty, 6) === 0)) {
            $wrong(__('Everything came back, so cancel this delivery instead. The goods go back to stock and stay to be delivered.'));
        }

        return $back;
    }

    /** @param  Collection<int, object>  $rows */
    private function bringBack(Document $note, User $user, Collection $rows, string $date): void
    {
        $company = Company::query()->findOrFail($note->company_id);
        $lines = $this->stock->bringBack($note, $company, $rows->mapWithKeys(fn ($r) => [(int) $r->id => ['share' => bcdiv($r->back, (string) $r->qty, 12), 'serials' => $r->backSerials]])->all(), $date);
        if ($lines) {
            $this->ledger->post($note, $company->id, $date, $lines, $user);
        }
        $orders = [];
        foreach ($rows as $row) {
            DB::table('delivery_note_items')->where('id', $row->id)->update(['came_back_qty' => $row->back, 'came_back_serials' => $row->backSerials ? implode("\n", $row->backSerials) : null]);
            if ($row->so_detail_id && ($line = DB::table('sales_order_items')->where('id', $row->so_detail_id)->lockForUpdate()->first(['id', 'parent_id', 'delivered_qty']))) {
                DB::table('sales_order_items')->where('id', $line->id)->update(['delivered_qty' => bcsub((string) $line->delivered_qty, $row->back, 6)]);
                $orders[(int) $line->parent_id] = true;
            }
        }
        foreach (array_keys($orders) as $order) {
            $this->chain->refresh('sales_order', $order);
        }
        $this->chain->refresh('delivery_note', (int) $note->getKey());
    }
}
