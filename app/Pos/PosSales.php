<?php

namespace App\Pos;

use App\Inventory\BatchSerial;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the POS screen asks the server (spec §6.4): the exact price of a cart
 * (promotions, taxes, points) worked out in the background, the sale itself
 * in one call (a normal sales invoice plus its payment, in the cashier's
 * shift), a price check, and refunds against a receipt.
 */
class PosSales
{
    public function __construct(private readonly DocumentService $documents) {}

    /** The cart priced exactly as its invoice will be, without saving anything. */
    public function quote(object $shift, array $cart): array
    {
        $data = app(SalesInvoiceController::class)->prepare($this->invoiceData($shift, $cart));

        return [
            'lines' => array_map(fn ($l) => [
                'item_id' => (int) $l['item_id'], 'item_name' => $l['item_name'] ?? null, 'qty' => (string) $l['qty'], 'rate' => (string) ($l['rate'] ?? '0'),
                'price_list_rate' => $l['price_list_rate'] ?? null, 'discount_percentage' => $l['discount_percentage'] ?? null, 'amount' => (string) $l['amount'],
                'is_free_item' => ! empty($l['is_free_item']),
            ], $data['items'] ?? []),
            'total' => (string) $data['total'], 'net_total' => (string) $data['net_total'], 'total_taxes' => (string) $data['total_taxes'], 'grand_total' => (string) $data['grand_total'],
            'referral_discount' => (string) ($data['referral_discount'] ?? '0'), 'loyalty_amount' => (string) ($data['loyalty_amount'] ?? '0'),
            'loyalty_balance' => $data['loyalty_balance'] ?? null,
            'due' => bcsub(bcsub((string) $data['grand_total'], (string) ($data['withholding_amount'] ?? '0'), 3), (string) ($data['loyalty_amount'] ?? '0'), 3),
        ];
    }

    /**
     * The sale: the invoice (stock out of the till's warehouse) and one payment
     * with a line per method, both submitted, in the shift. Cash beyond what is
     * due is change. Sending the same sale again returns the first one.
     *
     * @return array{invoice: Document, change: string}
     */
    public function checkout(object $shift, array $cart, User $user): array
    {
        if ($existing = Document::for(DocType::named('sales_invoice'))->newQuery()->where('pos_client_id', $cart['client_id'])->first()) {
            return ['invoice' => $existing, 'change' => '0.000'];
        }
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);
        $allowed = [(int) $profile->cash_method_id, ...DB::table('pos_profile_methods')->where(['parent_type' => 'pos_profile', 'parent_id' => $profile->id])->pluck('payment_method_id')->map(fn ($id) => (int) $id)->all()];

        return DB::transaction(function () use ($shift, $cart, $user, $profile, $allowed) {
            $quote = $this->quote($shift, $cart);
            $payments = collect($cart['payments'] ?? [])->filter(fn ($p) => is_numeric($p['amount'] ?? null) && bccomp((string) $p['amount'], '0', 3) > 0)->values();
            foreach ($payments as $p) {
                if (! in_array((int) $p['payment_method_id'], $allowed, true)) {
                    throw ValidationException::withMessages(['payments' => __('This till doesn\'t take that payment method.')]);
                }
            }
            // Cash beyond what is due is change; other methods can't pay more than is due.
            $paid = $payments->reduce(fn (string $s, $p) => bcadd($s, (string) $p['amount'], 3), '0');
            $change = bccomp($paid, $quote['due'], 3) > 0 ? bcsub($paid, $quote['due'], 3) : '0.000';
            $cash = $payments->firstWhere('payment_method_id', $profile->cash_method_id);
            if (bccomp($change, '0', 3) > 0 && (! $cash || bccomp((string) $cash['amount'], $change, 3) < 0)) {
                throw ValidationException::withMessages(['payments' => __('Only cash can be more than the total (the rest is change). Lower the other amounts.')]);
            }
            $walkIn = (int) ($cart['customer_id'] ?? 0) === 0 || (int) ($cart['customer_id'] ?? 0) === (int) $profile->customer_id;
            if ($walkIn && bccomp($paid, $quote['due'], 3) < 0) {
                throw ValidationException::withMessages(['payments' => __(':left is still to pay. A walk-in customer pays in full; choose the customer to sell on account.', ['left' => bcsub($quote['due'], $paid, 3)])]);
            }

            $invoice = $this->documents->create(DocType::named('sales_invoice'), $this->invoiceData($shift, $cart) + ['approval_pin' => $cart['approval_pin'] ?? null], $user);
            DB::table('sales_invoices')->where('id', $invoice->getKey())->update(['pos_shift_id' => $shift->id, 'pos_client_id' => $cart['client_id'], 'pos_paid_amount' => bcsub($paid, $change, 3)]);
            $invoice = $this->documents->submit($invoice->refresh(), $user);

            if ($payments->isNotEmpty()) {
                $lines = $payments->map(fn ($p) => ['payment_method_id' => (int) $p['payment_method_id'],
                    'amount' => (int) $p['payment_method_id'] === (int) $profile->cash_method_id ? bcsub((string) $p['amount'], $change, 3) : (string) $p['amount']])
                    ->filter(fn ($l) => bccomp($l['amount'], '0', 3) > 0)->values()->all();
                $payment = $this->documents->create(DocType::named('payment_entry'), [
                    'payment_type' => 'Receive', 'customer_id' => $invoice->customer_id, 'company_id' => $invoice->company_id, 'posting_date' => $invoice->posting_date->toDateString(),
                    'lines' => $lines, 'references' => [['reference_name' => $invoice->name, 'allocated_amount' => bcsub($paid, $change, 3)]],
                ]);
                DB::table('payment_entries')->where('id', $payment->getKey())->update(['pos_shift_id' => $shift->id, 'paid_with_type' => 'sales_invoice', 'paid_with_id' => $invoice->getKey(), 'paid_with' => $invoice->name]);
                $this->documents->submit($payment->refresh());
            }

            return ['invoice' => $invoice->refresh(), 'change' => $change];
        });
    }

    /** Name, price, promotion and stock of an item, without a cart. */
    public function priceCheck(object $shift, int $itemId): array
    {
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);
        $quote = $this->quote($shift, ['lines' => [['item_id' => $itemId, 'qty' => '1']]]);
        $line = $quote['lines'][0] ?? null;

        return [
            'item_id' => $itemId, 'item_name' => $line['item_name'] ?? DB::table('items')->where('id', $itemId)->value('item_name'),
            'price' => $line['price_list_rate'] ?? null, 'rate' => $line['rate'] ?? null, 'discount_percentage' => $line['discount_percentage'] ?? null,
            'free_items' => collect($quote['lines'])->where('is_free_item', true)->values()->all(),
            'stock' => (string) (DB::table('bins')->where(['item_id' => $itemId, 'warehouse_id' => $profile->warehouse_id])->value('actual_qty') ?? '0'),
        ];
    }

    /** A sale found by its receipt number, with what can still be returned. */
    public function sale(object $shift, string $number): array
    {
        $invoice = DB::table('sales_invoices')->where(['name' => trim($number), 'company_id' => $shift->company_id, 'docstatus' => 1])->first();
        if (! $invoice) {
            throw ValidationException::withMessages(['number' => __('No sale :number in this company. Check the number on the receipt.', ['number' => trim($number)])]);
        }

        return [
            'id' => (int) $invoice->id, 'name' => $invoice->name, 'posting_date' => (string) $invoice->posting_date,
            'customer' => DB::table('customers')->where('id', $invoice->customer_id)->value('customer_name'),
            'lines' => DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->orderBy('idx')->get()
                ->map(fn ($l) => ['invoice_detail_id' => (int) $l->id, 'item_id' => (int) $l->item_id, 'item_name' => $l->item_name, 'rate' => (string) $l->rate,
                    'qty' => (string) $l->qty, 'returnable' => bcsub((string) $l->qty, (string) $l->returned_qty, 6)])->all(),
        ];
    }

    /** A refund at the till: the chosen lines come back, the money goes out of the chosen method, in the shift. */
    public function refund(object $shift, array $request, User $user): Document
    {
        if ($existing = Document::for(DocType::named('sales_return'))->newQuery()->where('pos_client_id', $request['client_id'])->first()) {
            return $existing;
        }
        if (! empty($request['without_receipt'])) {
            return $this->refundWithoutReceipt($shift, $request, $user);
        }
        $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()->where(['company_id' => $shift->company_id, 'docstatus' => 1])->findOrFail($request['invoice_id']);
        $wanted = collect($request['lines'] ?? [])->filter(fn ($l) => is_numeric($l['qty'] ?? null) && bccomp((string) $l['qty'], '0', 6) > 0)->keyBy(fn ($l) => (int) $l['invoice_detail_id']);
        if ($wanted->isEmpty()) {
            throw ValidationException::withMessages(['lines' => __('Choose what comes back and how many.')]);
        }

        return DB::transaction(function () use ($shift, $request, $user, $invoice, $wanted) {
            $return = app(SalesInvoiceController::class)->makeReturn($invoice, $user);
            $rows = $this->documents->rows($return, 'items')->filter(fn ($r) => $wanted->has((int) $r->invoice_detail_id))
                ->map(fn ($r) => ['id' => $r->getKey(), 'item_id' => $r->item_id, 'qty' => (string) $wanted[(int) $r->invoice_detail_id]['qty']])->values()->all();
            $return = $this->documents->update($return, ['items' => $rows, 'refund_mode' => 'Refund', 'payment_method_id' => $request['payment_method_id'] ?? null,
                'approval_pin' => $request['approval_pin'] ?? null], $user);
            DB::table('sales_returns')->where('id', $return->getKey())->update(['pos_shift_id' => $shift->id, 'pos_client_id' => $request['client_id']]);

            return $this->documents->submit($return->refresh(), $user);
        });
    }

    /** No receipt (spec §6.4): the goods come back at today's price, always approved by a manager's PIN. */
    private function refundWithoutReceipt(object $shift, array $request, User $user): Document
    {
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);
        if (empty($request['lines'])) {
            throw ValidationException::withMessages(['lines' => __('Scan what comes back.')]);
        }

        return DB::transaction(function () use ($shift, $request, $user, $profile) {
            $return = $this->documents->create(DocType::named('sales_return'), [
                'customer_id' => ($request['customer_id'] ?? null) ?: $profile->customer_id, 'company_id' => $shift->company_id, 'posting_date' => now()->toDateString(),
                'without_receipt' => true, 'refund_mode' => 'Refund', 'payment_method_id' => $request['payment_method_id'] ?? null, 'update_stock' => true,
                'set_warehouse_id' => $profile->warehouse_id, 'price_list_id' => $profile->price_list_id, 'approval_pin' => $request['approval_pin'] ?? null,
                'items' => array_map(fn ($l) => array_filter(['item_id' => (int) $l['item_id'], 'qty' => (string) $l['qty'], 'warehouse_id' => $profile->warehouse_id,
                    'serial_nos' => ! empty($l['serial_nos']) ? implode("\n", (array) $l['serial_nos']) : null], fn ($v) => $v !== null), array_values($request['lines'])),
            ], $user);
            DB::table('sales_returns')->where('id', $return->getKey())->update(['pos_shift_id' => $shift->id, 'pos_client_id' => $request['client_id']]);

            return $this->documents->submit($return->refresh(), $user);
        });
    }

    /**
     * A batch item's line, split over the batches that will leave: earliest expiry first, never expired
     * (spec §6.4). Other lines are kept, with their serial numbers one per line.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(array $cart, object $profile): array
    {
        $today = now()->toDateString();
        $out = [];
        foreach (array_values($cart['lines'] ?? []) as $line) {
            $item = DB::table('items')->find((int) $line['item_id']);
            $base = array_filter(['item_id' => (int) $line['item_id'], 'discount_percentage' => $line['discount_percentage'] ?? null, 'warehouse_id' => $profile->warehouse_id,
                'serial_nos' => ! empty($line['serial_nos']) ? implode("\n", (array) $line['serial_nos']) : null], fn ($v) => $v !== null);
            if (! $item?->has_batch_no) {
                $out[] = $base + ['qty' => (string) $line['qty']];

                continue;
            }
            $left = bcadd((string) $line['qty'], '0', 6);
            $batches = DB::table('batches')->where(['item_id' => $item->id, 'is_enabled' => true])
                ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today))->orderByRaw('expiry_date asc nulls last')->orderBy('id')->get();
            foreach ($batches as $batch) {
                $have = app(BatchSerial::class)->batchQty((int) $batch->id, (int) $profile->warehouse_id, $today);
                if (bccomp($have, '0', 6) <= 0) {
                    continue;
                }
                $take = bccomp($have, $left, 6) < 0 ? $have : $left;
                $out[] = $base + ['qty' => $take, 'batch_id' => (int) $batch->id];
                $left = bcsub($left, $take, 6);
                if (bccomp($left, '0', 6) <= 0) {
                    break;
                }
            }
            if (bccomp($left, '0', 6) > 0) {
                throw ValidationException::withMessages(['lines' => __('Only :have of :item is in stock here in batches that haven\'t expired.', [
                    'have' => rtrim(rtrim(bcsub((string) $line['qty'], $left, 6), '0'), '.') ?: '0', 'item' => $item->item_name])]);
            }
        }

        return $out;
    }

    private function invoiceData(object $shift, array $cart): array
    {
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);

        return array_filter([
            'customer_id' => ($cart['customer_id'] ?? null) ?: $profile->customer_id, 'company_id' => $shift->company_id, 'posting_date' => now()->toDateString(),
            'set_warehouse_id' => $profile->warehouse_id, 'update_stock' => true, 'price_list_id' => $profile->price_list_id,
            'referral_code' => $cart['referral_code'] ?? null, 'redeem_points' => $cart['redeem_points'] ?? null,
            'items' => $this->lines($cart, $profile),
        ], fn ($v) => $v !== null && $v !== '');
    }
}
