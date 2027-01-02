<?php

namespace App\Selling;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\SecurityLog;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deposits on sales orders (Aga, 2027-01-02): part of the price, paid before the goods arrive. The money is a
 * Payment of the customer and stays on their account as credit; the order's invoices take it off what they ask.
 * In another currency that holds as long as the invoice keeps the order's rate, so no exchange difference arises.
 */
class Deposits
{
    public const USE = 'Use';

    public const KEEP = 'Keep';

    public const BACK = 'Back';

    public function __construct(private readonly DocumentService $documents) {}

    /** The order's deposit, received when it is submitted. */
    public function receive(Document $order): void
    {
        if (! $order->paid_now_method_id || bccomp((string) ($order->paid_now_amount ?? '0'), '0', 3) <= 0) {
            return;
        }
        $this->pay($order, ['payment_type' => 'Receive', 'posting_date' => $order->posting_date->toDateString()], (int) $order->paid_now_method_id, (string) $order->paid_now_amount);
    }

    private function pay(Document $order, array $values, int $method, string $amount): Document
    {
        $payment = $this->documents->create(DocType::named('payment_entry'), $values + [
            'customer_id' => $order->customer_id, 'company_id' => $order->company_id,
            'lines' => [['payment_method_id' => $method, 'amount' => $amount, 'exchange_rate' => $order->conversion_rate]],
        ]);
        DB::table('payment_entries')->where('id', $payment->getKey())->update(['paid_with_type' => 'sales_order', 'paid_with_id' => $order->getKey(), 'paid_with' => $order->name]);

        return $this->documents->submit($payment->refresh());
    }

    /** The submitted payment of an order's deposit, or null. */
    public function of(int $orderId, bool $lock = false): ?object
    {
        return DB::table('payment_entries')->where(['paid_with_type' => 'sales_order', 'paid_with_id' => $orderId, 'docstatus' => 1, 'payment_type' => 'Receive'])
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('id')->first();
    }

    /** The payment that gave it back, or null. */
    public function refundOf(int $paymentId): ?object
    {
        return DB::table('payment_entries')->where(['refund_of_id' => $paymentId, 'docstatus' => 1])->first();
    }

    /** What is left of it, in the company's currency. */
    public static function left(object $payment): string
    {
        return bcsub((string) $payment->unallocated_amount, (string) $payment->advance_used, 3);
    }

    /** An amount in the company's currency, in the order's: all of the payment is exactly what was paid. */
    public static function inCurrency(object $payment, string $base): string
    {
        $line = DB::table('payment_entry_lines')->where(['parent_type' => 'payment_entry', 'parent_id' => $payment->id])->first(['amount', 'base_amount', 'exchange_rate']);
        if (! $line || bccomp($base, (string) $line->base_amount, 3) === 0) {
            return $line ? (string) $line->amount : $base;
        }

        return bcadd(bcdiv($base, (string) $line->exchange_rate, 9), '0.0005', 3);
    }

    /**
     * The deposits an invoice can use: those of the orders its lines come from, unless the customer keeps them as credit.
     *
     * @return array{list: list<array{payment: int, name: string, order: string, left: string, base: string}>, otherRate: ?string}
     *                                                                                                                             left in the invoice's currency, base in the company's; otherRate: an order whose deposit came in at another rate
     */
    public function forInvoice(array $invoice, iterable $rows): array
    {
        $lines = collect($rows)->map(fn ($row) => (int) (((array) $row)['so_detail_id'] ?? 0))->filter()->unique();
        $orders = $lines->isEmpty() ? collect() : DB::table('sales_orders')->where(['docstatus' => 1, 'customer_id' => $invoice['customer_id'] ?? 0, 'company_id' => $invoice['company_id'] ?? 0, 'currency_id' => $invoice['currency_id'] ?? 0])
            ->whereIn('id', DB::table('sales_order_items')->select('parent_id')->where('parent_type', 'sales_order')->whereIn('id', $lines))
            ->where(fn ($q) => $q->whereNull('closed_deposit')->orWhere('closed_deposit', self::USE))->orderBy('id')->get(['id', 'name', 'conversion_rate']);
        $list = [];
        $otherRate = null;
        foreach ($orders as $order) {
            $payment = $this->of((int) $order->id);
            if (! $payment || bccomp($base = self::left($payment), '0', 3) <= 0) {
                continue;
            }
            if (! Decimal::is($invoice['conversion_rate'] ?? null) || bccomp((string) $invoice['conversion_rate'], (string) $order->conversion_rate, 9) !== 0) {
                $otherRate ??= $order->name;

                continue;
            }
            $list[] = ['payment' => (int) $payment->id, 'name' => $payment->name, 'order' => $order->name, 'left' => self::inCurrency($payment, $base), 'base' => $base];
        }

        return ['list' => $list, 'otherRate' => $otherRate];
    }

    /** What an invoice takes off: the deposits left, no more than it asks. */
    public static function amount(array $deposits, string $owed): string
    {
        $sum = array_reduce($deposits['list'], fn (string $s, array $d) => bcadd($s, $d['left'], 3), '0');
        $amount = bccomp($sum, $owed, 3) > 0 ? $owed : $sum;

        return bccomp($amount, '0', 3) > 0 ? bcadd($amount, '0', 3) : '0.000';
    }

    /** On an invoice's submit, before "paid now" takes the rest: its orders' deposits come off what it still asks. Nothing is posted: the money is on the customer's account already. */
    public function useOn(Document $invoice): void
    {
        $deposits = $this->forInvoice($invoice->getAttributes(), $this->documents->rows($invoice, 'items')->map->getAttributes());
        $owed = (string) DB::table('sales_invoices')->where('id', $invoice->getKey())->lockForUpdate()->value('outstanding_amount');
        $left = $owed;
        $idx = (int) DB::table('credit_allocations')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->getKey()])->max('idx');
        foreach ($deposits['list'] as $deposit) {
            // Locked and read again, in case it was used meanwhile.
            $payment = DB::table('payment_entries')->where('id', $deposit['payment'])->lockForUpdate()->first();
            $base = self::left($payment);
            if (bccomp($left, '0', 3) <= 0 || bccomp($base, '0', 3) <= 0) {
                continue;
            }
            $amount = self::inCurrency($payment, $base);
            if (bccomp($amount, $left, 3) > 0) {
                $amount = $left;
                $part = bcadd(bcmul($left, (string) $invoice->conversion_rate, 9), '0.0005', 3);
                $base = bccomp($part, $base, 3) < 0 ? $part : $base;
            }
            DB::table('credit_allocations')->insert([
                'parent_type' => 'sales_invoice', 'parent_id' => $invoice->getKey(), 'parent_field' => 'advances', 'idx' => ++$idx,
                'source_type' => 'payment_entry', 'source_id' => $payment->id, 'source_name' => $payment->name, 'posting_date' => $invoice->posting_date->toDateString(),
                'amount' => $amount, 'source_amount' => $base, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('payment_entries')->where('id', $payment->id)->increment('advance_used', $base);
            $left = bcsub($left, $amount, 3);
        }
        $used = bcsub($owed, $left, 3);
        if (bccomp($used, '0', 3) > 0) {
            Credits::settle('sales_invoice', (int) $invoice->getKey(), $used);
        }
        DB::table('sales_invoices')->where('id', $invoice->getKey())->update(['deposit_amount' => $used]);
    }

    /** What is left of the deposit, paid back to the customer. Money leaves the company, so a manager agrees. */
    public function giveBack(Document $order, int $method, ?string $pin, User $user): Document
    {
        $payment = $this->of((int) $order->getKey(), lock: true);
        $base = $payment ? self::left($payment) : '0';
        if (bccomp($base, '0', 3) <= 0) {
            throw ValidationException::withMessages(['data.deposit' => __('Nothing is left of the deposit. Choose another answer.')]);
        }
        if ($wrong = self::methodError($method, (int) $order->company_id, (int) $order->currency_id)) {
            throw ValidationException::withMessages(['data.method' => $wrong]);
        }
        $approvals = app(Approvals::class);
        $approver = $approvals->canApprove($user) ? $user : (filled($pin) ? $approvals->approverFor((string) $pin) : null);
        if (! $approver) {
            throw ValidationException::withMessages(['data.pin' => filled($pin)
                ? __('That approval PIN doesn\'t belong to a manager. Check it and type it again.') : __('Type the manager PIN first.')]);
        }
        $amount = self::inCurrency($payment, $base);
        app(SecurityLog::class)->record(SecurityLog::OVERRIDE_APPROVED, [
            'document' => $order->docType()->displayLabel().' '.$order->name, 'reasons' => [__('The deposit of :amount is given back.', ['amount' => $amount])], 'approved_by' => $approver->name,
        ]);

        return $this->pay($order, ['payment_type' => 'Pay', 'posting_date' => now()->toDateString(), 'refund_of_id' => $payment->id], $method, $amount);
    }

    /** A cancelled order's deposit goes with it, and what was given back of it: first the giving back, then the deposit. */
    public function cancel(Document $order): void
    {
        $payments = Document::for(DocType::named('payment_entry'))->newQuery()
            ->where(['paid_with_type' => 'sales_order', 'paid_with_id' => $order->getKey(), 'docstatus' => 1])->orderByDesc('id')->get();
        foreach ($payments as $payment) {
            $this->documents->cancel($payment);
        }
    }

    /** The documents an order's deposit was used on. */
    public function usedOn(int $paymentId): Collection
    {
        return DB::table('credit_allocations')->where(['source_type' => 'payment_entry', 'source_id' => $paymentId])->orderBy('id')->get(['parent_type', 'parent_id', 'amount'])
            ->map(fn ($a) => (object) ['type' => $a->parent_type, 'id' => (int) $a->parent_id, 'name' => DB::table($a->parent_type.'s')->where('id', $a->parent_id)->value('name')]);
    }

    /** Why money in this currency can't go through the payment method, or null. */
    public static function methodError(int $methodId, int $companyId, int $currencyId): ?string
    {
        $method = DB::table('payment_methods')->join('accounts', 'accounts.id', '=', 'payment_methods.account_id')
            ->where('payment_methods.id', $methodId)->first(['payment_methods.*', 'accounts.account_currency_id']);
        if (! $method || (int) $method->company_id !== $companyId || ! $method->is_enabled) {
            return __('Choose an enabled payment method of this company.');
        }

        return (int) ($method->account_currency_id ?: Company::query()->whereKey($companyId)->value('default_currency_id')) !== $currencyId
            ? __(':method is in another currency than the order. Choose a method in the order\'s currency.', ['method' => $method->method_name]) : null;
    }
}
