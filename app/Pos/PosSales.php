<?php

namespace App\Pos;

use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\StockLedger;
use App\Inventory\VariantUnits;
use App\Metadata\DataTranslations;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\Controllers\SalesReturnController;
use App\Selling\PricingRules;
use App\Support\Decimal;
use App\Support\ErrorReference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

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

        $units = $this->units($data['items'] ?? []);

        return [
            'lines' => array_map(fn ($l) => [
                'item_id' => (int) $l['item_id'], ...$units((int) $l['item_id'], $l['uom_id'] ?? null), 'item_name' => $l['item_name'] ?? null, 'qty' => (string) $l['qty'], 'rate' => (string) ($l['rate'] ?? '0'),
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
            $payments = collect($cart['payments'] ?? [])->filter(fn ($p) => Decimal::is($p['amount'] ?? null) && bccomp((string) $p['amount'], '0', 3) > 0)->values();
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
            DB::table('sales_invoices')->where('id', $invoice->getKey())->update(['pos_shift_id' => $shift->id, 'pos_client_id' => $cart['client_id'], 'pos_paid_amount' => bcsub($paid, $change, 3),
                'pos_sold_at' => now()]);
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

    /**
     * A sale made while the till was offline (spec §6.4), sent when the connection
     * returned: recorded at the prices the till charged, on the day it was made,
     * paid in cash. If its stock was gone the sale still goes through; the earliest
     * sale wins and the later one is flagged for a manager. A sale that can't be
     * recorded at all is held with the reason, never lost.
     *
     * @return array{status: 'done'|'held', name?: string, error?: string}
     */
    public function syncOffline(object $shift, array $sale): array
    {
        if ($name = DB::table('sales_invoices')->where('pos_client_id', $sale['client_id'])->value('name')) {
            return ['status' => 'done', 'name' => $name];
        }
        if ($hold = DB::table('pos_offline_holds')->where('client_id', $sale['client_id'])->first()) {
            return ['status' => 'held', 'error' => $hold->error];
        }
        $soldAt = Carbon::parse($sale['sold_at'] ?? now());
        $soldAt = $soldAt->isAfter(now()->addMinutes(5)) ? now() : $soldAt; // a till clock ahead of time doesn't date sales in the future

        try {
            StockLedger::$allowNegative = PricingRules::$paused = true;
            $name = DB::transaction(function () use ($shift, $sale, $soldAt) {
                $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);
                $data = $this->invoiceData($shift, ['customer_id' => $sale['customer_id'] ?? null, 'lines' => $sale['lines'] ?? []], allowShort: true);
                $data['posting_date'] = $soldAt->toDateString();
                foreach ($data['items'] as $i => $row) {
                    $charged = collect($sale['lines'])->first(fn ($l) => (int) $l['item_id'] === (int) $row['item_id'] && (int) ($l['uom_id'] ?? 0) === (int) ($row['uom_id'] ?? 0));
                    $data['items'][$i]['rate'] = isset($charged['rate']) ? (string) $charged['rate'] : null; // what the till charged
                    unset($data['items'][$i]['discount_percentage']);
                }
                $invoice = $this->documents->create(DocType::named('sales_invoice'), $data);
                $review = $this->shortages($invoice, $profile, $soldAt);
                $cash = bcadd((string) ($sale['cash'] ?? '0'), '0', 3);
                $invoice->refresh();
                $due = bcsub((string) $invoice->grand_total, (string) $invoice->withholding_amount, 3);
                if (bccomp($cash, $due, 3) !== 0) {
                    $review[] = __('The till took :cash in cash; the invoice comes to :due.', ['cash' => $cash, 'due' => $due]);
                }
                DB::table('sales_invoices')->where('id', $invoice->getKey())->update(['pos_shift_id' => $shift->id, 'pos_client_id' => $sale['client_id'], 'pos_offline' => true,
                    'pos_sold_at' => $soldAt, 'pos_paid_amount' => bccomp($cash, $due, 3) < 0 ? $cash : $due, 'pos_review' => $review ? implode(' ', $review) : null]);
                $invoice = $this->documents->submit($invoice->refresh());

                $amount = bccomp($cash, $due, 3) < 0 ? $cash : $due;
                if (bccomp($amount, '0', 3) > 0) {
                    $payment = $this->documents->create(DocType::named('payment_entry'), [
                        'payment_type' => 'Receive', 'customer_id' => $invoice->customer_id, 'company_id' => $invoice->company_id, 'posting_date' => $soldAt->toDateString(),
                        'lines' => [['payment_method_id' => $profile->cash_method_id, 'amount' => $amount]], 'references' => [['reference_name' => $invoice->name, 'allocated_amount' => $amount]],
                    ]);
                    DB::table('payment_entries')->where('id', $payment->getKey())->update(['pos_shift_id' => $shift->id, 'paid_with_type' => 'sales_invoice', 'paid_with_id' => $invoice->getKey(), 'paid_with' => $invoice->name]);
                    $this->documents->submit($payment->refresh());
                }

                return $invoice->name;
            });

            return ['status' => 'done', 'name' => $name];
        } catch (Throwable $e) {
            $error = $e instanceof ValidationException ? collect($e->errors())->flatten()->join(' ') : __('Unexpected error (:reference).', ['reference' => ErrorReference::current()]);
            $e instanceof ValidationException || report($e);
            DB::table('pos_offline_holds')->insert(['pos_shift_id' => $shift->id, 'client_id' => $sale['client_id'], 'payload' => json_encode($sale), 'error' => $error,
                'sold_at' => $soldAt, 'created_at' => now(), 'updated_at' => now()]);

            return ['status' => 'held', 'error' => $error];
        } finally {
            StockLedger::$allowNegative = PricingRules::$paused = false;
        }
    }

    /**
     * Where an offline sale finds its stock gone: the sales made after it that took that stock are flagged
     * (the earliest sale wins); what they don't cover flags this one.
     *
     * @return list<string> why this sale needs a review
     */
    private function shortages(Document $invoice, object $profile, Carbon $soldAt): array
    {
        $review = [];
        $qty = []; // what leaves stock: the items themselves, and a bundle's items instead of the bundle
        foreach (DB::table('sales_invoice_items as l')->join('items', 'items.id', '=', 'l.item_id')->where(['l.parent_type' => 'sales_invoice', 'l.parent_id' => $invoice->getKey()])
            ->get(['l.item_id', 'l.stock_qty', 'items.is_stock_item']) as $line) {
            foreach (Bundles::parts((int) $line->item_id) ?? ($line->is_stock_item ? [(int) $line->item_id => '1'] : []) as $id => $each) {
                $qty[$id] = bcadd($qty[$id] ?? '0', bcmul((string) $line->stock_qty, $each, 6), 6);
            }
        }
        $needs = DB::table('items')->whereIn('id', array_keys($qty))->orderBy('id')->get(['id as item_id', 'item_name'])
            ->each(fn (object $need) => $need->qty = $qty[$need->item_id]);
        foreach ($needs as $need) {
            $have = (string) (DB::table('bins')->where(['item_id' => $need->item_id, 'warehouse_id' => $profile->warehouse_id])->value('actual_qty') ?? '0');
            $short = bcsub((string) $need->qty, bccomp($have, '0', 6) > 0 ? $have : '0', 6);
            if (bccomp($short, '0', 6) <= 0) {
                continue;
            }
            // From the stock movements, so a bundle that took the item counts too.
            $later = DB::table('stock_ledger_entries as l')->join('sales_invoices as i', fn ($j) => $j->on('i.id', '=', 'l.voucher_id')->where('l.voucher_type', 'sales_invoice'))
                ->where(['i.docstatus' => 1, 'l.is_cancelled' => false, 'l.item_id' => $need->item_id, 'l.warehouse_id' => $profile->warehouse_id])->where('l.actual_qty', '<', 0)
                ->whereRaw('coalesce(i.pos_sold_at, i.created_at) > ?', [$soldAt])->orderByRaw('coalesce(i.pos_sold_at, i.created_at) desc')
                ->get(['i.id', 'i.pos_review', DB::raw('-l.actual_qty as stock_qty')]);
            foreach ($later as $sale) {
                if (bccomp($short, '0', 6) <= 0) {
                    break;
                }
                $note = __(':item: sold after an earlier offline sale (:name) that had taken the stock; stock went below zero.', ['item' => $need->item_name, 'name' => $invoice->name]);
                DB::table('sales_invoices')->where('id', $sale->id)->update(['pos_review' => trim(($sale->pos_review ? $sale->pos_review.' ' : '').$note), 'pos_reviewed_at' => null, 'pos_reviewed_by' => null]);
                $short = bcsub($short, (string) $sale->stock_qty, 6);
            }
            if (bccomp($short, '0', 6) > 0) {
                $review[] = __(':item: sold offline after the stock was gone; stock went below zero by :qty.', ['item' => $need->item_name, 'qty' => rtrim(rtrim($short, '0'), '.')]);
            }
        }

        return $review;
    }

    /** Name, price, promotion and stock of an item, without a cart. */
    public function priceCheck(object $shift, int $itemId, ?int $uomId = null): array
    {
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);
        $quote = $this->quote($shift, ['lines' => [['item_id' => $itemId, 'uom_id' => $uomId, 'qty' => '1']]]);
        $line = $quote['lines'][0] ?? null;

        return [
            // Stock is counted in the stock unit, so it is named beside a set's price.
            'stock_uom' => filled($line['uom'] ?? null) ? $this->unitName((int) DB::table('items')->where('id', $itemId)->value('stock_uom_id')) : null,
            'item_id' => $itemId, 'uom' => $line['uom'] ?? null, 'item_name' => $line['item_name'] ?? DB::table('items')->where('id', $itemId)->value('item_name'),
            'price' => $line['price_list_rate'] ?? null, 'rate' => $line['rate'] ?? null, 'discount_percentage' => $line['discount_percentage'] ?? null,
            'free_items' => collect($quote['lines'])->where('is_free_item', true)->values()->all(),
            'stock' => (string) (DB::table('bins')->where(['item_id' => $itemId, 'warehouse_id' => $profile->warehouse_id])->value('actual_qty') ?? '0'),
        ];
    }

    /** A sale found by its receipt number, with what can still be returned. */
    public function sale(object $shift, string $number): array
    {
        $number = trim($number);
        $invoice = DB::table('sales_invoices')->where(['company_id' => $shift->company_id, 'docstatus' => 1])
            // An offline receipt carries "OFF-" and the start of the till's own id for the sale.
            ->where(fn ($q) => str_starts_with(strtoupper($number), 'OFF-') && strlen($number) >= 12
                ? $q->whereRaw('lower(pos_client_id::text) like ?', [strtolower(substr($number, 4)).'%'])
                : $q->where('name', $number))->first();
        if (! $invoice) {
            throw ValidationException::withMessages(['number' => __('No sale :number in this company. Check the number on the receipt.', ['number' => trim($number)])]);
        }

        $rows = DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->orderBy('idx')->get();
        $units = $this->units($rows);

        return [
            'id' => (int) $invoice->id, 'name' => $invoice->name, 'posting_date' => (string) $invoice->posting_date,
            'customer' => DB::table('customers')->where('id', $invoice->customer_id)->value('customer_name'),
            'lines' => $rows->map(fn ($l) => ['invoice_detail_id' => (int) $l->id, 'item_id' => (int) $l->item_id, ...$units((int) $l->item_id, $l->uom_id), 'item_name' => $l->item_name, 'rate' => (string) $l->rate,
                'qty' => (string) $l->qty, 'returnable' => bcsub((string) $l->qty, (string) $l->returned_qty, 6)])->all(),
        ];
    }

    /** What a refund will come to, worked out as the return itself will be (its discounts and taxes), without saving anything. */
    public function refundQuote(object $shift, array $request): array
    {
        $wanted = collect($request['lines'] ?? [])->filter(fn ($l) => is_array($l) && Decimal::is($l['qty'] ?? null) && bccomp((string) $l['qty'], '0', 6) > 0);
        if (! empty($request['without_receipt'])) {
            $data = $this->noReceiptData($shift, ['lines' => $wanted->filter(fn ($l) => filled($l['item_id'] ?? null))->all()] + $request);
        } else {
            $invoice = DB::table('sales_invoices')->where(['company_id' => $shift->company_id, 'docstatus' => 1])->find((int) ($request['invoice_id'] ?? 0));
            abort_unless((bool) $invoice, 404);
            $wanted = $wanted->keyBy(fn ($l) => (int) ($l['invoice_detail_id'] ?? 0));
            $rows = DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->whereIn('id', $wanted->keys())->orderBy('idx')->get();
            $data = ['customer_id' => $invoice->customer_id, 'company_id' => $invoice->company_id, 'return_against_id' => $invoice->id, 'posting_date' => now()->toDateString(),
                'items' => $rows->map(function ($r) use ($wanted) {
                    $left = bcsub((string) $r->qty, (string) $r->returned_qty, 6);
                    $qty = (string) $wanted[(int) $r->id]['qty'];

                    return ['invoice_detail_id' => $r->id, 'item_id' => $r->item_id, 'qty' => bccomp($qty, $left, 6) > 0 ? $left : $qty];
                })->all()];
        }

        return ['grand_total' => $data['items'] ? (string) app(SalesReturnController::class)->prepare($data)['grand_total'] : '0.000'];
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
        $wanted = collect($request['lines'] ?? [])->filter(fn ($l) => Decimal::is($l['qty'] ?? null) && bccomp((string) $l['qty'], '0', 6) > 0)->keyBy(fn ($l) => (int) $l['invoice_detail_id']);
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
        if (empty($request['lines'])) {
            throw ValidationException::withMessages(['lines' => __('Scan what comes back.')]);
        }

        return DB::transaction(function () use ($shift, $request, $user) {
            $return = $this->documents->create(DocType::named('sales_return'), $this->noReceiptData($shift, $request), $user);
            DB::table('sales_returns')->where('id', $return->getKey())->update(['pos_shift_id' => $shift->id, 'pos_client_id' => $request['client_id']]);

            return $this->documents->submit($return->refresh(), $user);
        });
    }

    private function noReceiptData(object $shift, array $request): array
    {
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);

        return [
            'customer_id' => ($request['customer_id'] ?? null) ?: $profile->customer_id, 'company_id' => $shift->company_id, 'posting_date' => now()->toDateString(),
            'without_receipt' => true, 'refund_mode' => 'Refund', 'payment_method_id' => $request['payment_method_id'] ?? null, 'update_stock' => true,
            'set_warehouse_id' => $profile->warehouse_id, 'price_list_id' => $profile->price_list_id, 'approval_pin' => $request['approval_pin'] ?? null,
            'items' => array_map(fn ($l) => array_filter(['item_id' => (int) $l['item_id'], 'uom_id' => ($l['uom_id'] ?? null) ?: null, 'qty' => (string) $l['qty'], 'warehouse_id' => $profile->warehouse_id,
                'serial_nos' => ! empty($l['serial_nos']) ? implode("\n", (array) $l['serial_nos']) : null], fn ($v) => $v !== null), array_values($request['lines'])),
        ];
    }

    /**
     * A batch item's line, split over the batches that will leave: earliest expiry first, never expired
     * (spec §6.4). Other lines are kept, with their serial numbers one per line.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(array $cart, object $profile, bool $allowShort = false): array
    {
        $today = now()->toDateString();
        $out = [];
        $taken = []; // stock units a batch gave to the lines above (pieces and sets of one item)
        foreach (array_values($cart['lines'] ?? []) as $n => $line) {
            if (! Decimal::is($line['qty'] ?? null)) {
                throw ValidationException::withMessages(['lines' => __('Line :n: the quantity must be a number, e.g. 2 or 1.5.', ['n' => $n + 1])]);
            }
            $item = DB::table('items')->find((int) $line['item_id']);
            $base = array_filter(['item_id' => (int) $line['item_id'], 'uom_id' => ($line['uom_id'] ?? null) ?: null, 'discount_percentage' => $line['discount_percentage'] ?? null, 'warehouse_id' => $profile->warehouse_id,
                'serial_nos' => ! empty($line['serial_nos']) ? implode("\n", (array) $line['serial_nos']) : null], fn ($v) => $v !== null);
            if (! $item?->has_batch_no) {
                $out[] = $base + ['qty' => (string) $line['qty']];

                continue;
            }
            $left = bcadd((string) $line['qty'], '0', 6);
            // A set or carton comes whole out of one batch.
            $unit = filled($base['uom_id'] ?? null) && (int) $base['uom_id'] !== (int) $item->stock_uom_id ? (int) $base['uom_id'] : null;
            $factor = $unit ? (VariantUnits::of((int) $item->id)[$unit] ?? '1') : '1';
            $batches = DB::table('batches')->where(['item_id' => $item->id, 'is_enabled' => true])
                ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today))->orderByRaw('expiry_date asc nulls last')->orderBy('id')->get();
            foreach ($batches as $batch) {
                $have = bcsub(app(BatchSerial::class)->batchQty((int) $batch->id, (int) $profile->warehouse_id, $today), $taken[$batch->id] ?? '0', 6);
                if ($unit && bccomp($have, bcmul($left, $factor, 6), 6) < 0) {
                    $have = bcdiv($have, $factor, 0);
                } elseif ($unit) {
                    $have = $left;
                }
                if (bccomp($have, '0', 6) <= 0) {
                    continue;
                }
                $take = bccomp($have, $left, 6) < 0 ? $have : $left;
                $out[] = $base + ['qty' => $take, 'batch_id' => (int) $batch->id];
                $taken[$batch->id] = bcadd($taken[$batch->id] ?? '0', bcmul($take, $factor, 6), 6);
                $left = bcsub($left, $take, 6);
                if (bccomp($left, '0', 6) <= 0) {
                    break;
                }
            }
            if (bccomp($left, '0', 6) > 0 && $allowShort && isset($batch)) {
                // Offline: what no batch has left still goes out of the last batch (below zero, flagged).
                $last = array_key_last($out);
                $last !== null && ($out[$last]['batch_id'] ?? null) === (int) $batch->id ? $out[$last]['qty'] = bcadd($out[$last]['qty'], $left, 6) : $out[] = $base + ['qty' => $left, 'batch_id' => (int) $batch->id];
                $left = '0';
            }
            if (bccomp($left, '0', 6) > 0 && $unit) {
                throw ValidationException::withMessages(['lines' => __('Only :have × :unit of :item can be taken here from batches that haven\'t expired, each from one batch. Sell the rest in the stock unit.', [
                    'have' => rtrim(rtrim(bcsub((string) $line['qty'], $left, 6), '0'), '.') ?: '0', 'unit' => $this->unitName($unit), 'item' => $item->item_name])]);
            }
            if (bccomp($left, '0', 6) > 0) {
                throw ValidationException::withMessages(['lines' => __('Only :have of :item is in stock here in batches that haven\'t expired.', [
                    'have' => rtrim(rtrim(bcsub((string) $line['qty'], $left, 6), '0'), '.') ?: '0', 'item' => $item->item_name])]);
            }
        }

        return $out;
    }

    /** Names each line's unit; null for the stock unit, which the till doesn't mention. */
    private function units(iterable $rows): \Closure
    {
        $stock = DB::table('items')->whereIn('id', collect($rows)->pluck('item_id')->filter())->pluck('stock_uom_id', 'id');

        return fn (int $item, mixed $uom) => blank($uom) || (int) $uom === (int) ($stock[$item] ?? 0)
            ? ['uom_id' => null, 'uom' => null] : ['uom_id' => (int) $uom, 'uom' => $this->unitName((int) $uom)];
    }

    private function unitName(int $uom): string
    {
        return DataTranslations::map('uom', 'uom_name')[$uom] ?? (string) DB::table('uoms')->where('id', $uom)->value('uom_name');
    }

    private function invoiceData(object $shift, array $cart, bool $allowShort = false): array
    {
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);

        return array_filter([
            'customer_id' => ($cart['customer_id'] ?? null) ?: $profile->customer_id, 'company_id' => $shift->company_id, 'posting_date' => now()->toDateString(),
            'set_warehouse_id' => $profile->warehouse_id, 'update_stock' => true, 'price_list_id' => $profile->price_list_id,
            'referral_code' => $cart['referral_code'] ?? null, 'redeem_points' => $cart['redeem_points'] ?? null,
            'items' => $this->lines($cart, $profile, $allowShort),
        ], fn ($v) => $v !== null && $v !== '');
    }
}
