<?php

namespace App\Billing;

use App\Billing\Gateways\PaymentGateway;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Subscription payments (spec §8.4): each one extends the customer's paid
 * period by its months, from the end of the current period (or today, if that
 * has passed). A wrong payment is voided, never deleted: only the latest one,
 * and its months come off again.
 */
class Payments
{
    /** @return array<string, PaymentGateway> key => gateway */
    public function gateways(): array
    {
        return collect(config('zanix.payment_gateways', []))->map(fn (string $class) => app($class))->keyBy(fn (PaymentGateway $g) => $g->key())->all();
    }

    public function record(Tenant $tenant, string $amount, int $months, string $gateway, string $receivedOn, ?string $reference, ?string $note, ?string $by): SubscriptionPayment
    {
        if (! isset($this->gateways()[$gateway])) {
            throw ValidationException::withMessages(['gateway' => __('Choose how it was paid.')]);
        }
        if (! Decimal::is($amount) || bccomp($amount, '0', 2) <= 0 || $months < 1 || $months > 36) {
            throw ValidationException::withMessages(['amount' => __('Enter the amount paid and the months it covers (1 to 36).')]);
        }
        $from = $tenant->paid_until && $tenant->paid_until->isFuture() ? $tenant->paid_until->copy()->addDay() : now()->startOfDay();
        $until = $from->copy()->addMonthsNoOverflow($months)->subDay();

        $payment = SubscriptionPayment::query()->create([
            'tenant_id' => $tenant->id, 'tenant_name' => $tenant->name, 'amount' => $amount, 'gateway' => $gateway, 'reference' => $reference, 'months' => $months,
            'covers_from' => $from->toDateString(), 'covers_until' => $until->toDateString(), 'received_on' => Carbon::parse($receivedOn)->toDateString(),
            'note' => $note, 'recorded_by' => $by,
        ]);
        app(Lifecycle::class)->paidUntil($tenant, $until->toDateString());

        return $payment;
    }

    public function void(SubscriptionPayment $payment, string $reason, ?string $by): void
    {
        $latest = SubscriptionPayment::query()->where('tenant_id', $payment->tenant_id)->whereNull('voided_at')->orderByDesc('covers_until')->orderByDesc('id')->first();
        if ($payment->voided_at || $latest?->id !== $payment->id) {
            throw ValidationException::withMessages(['payment' => __('Only the latest payment of a customer can be voided. Void the later ones first.')]);
        }
        $payment->forceFill(['voided_at' => now(), 'voided_by' => $by, 'void_reason' => trim($reason)])->save();
        $tenant = Tenant::query()->find($payment->tenant_id);
        if ($tenant) {
            $before = SubscriptionPayment::query()->where('tenant_id', $tenant->id)->whereNull('voided_at')->max('covers_until');
            $tenant->forceFill(['paid_until' => $before])->save();
            app(Lifecycle::class)->refresh($tenant);
        }
    }

    /** Money received in a month (non-voided payments), for the dashboard. */
    public function receivedIn(Carbon $month): string
    {
        return (string) SubscriptionPayment::query()->whereNull('voided_at')
            ->whereBetween('received_on', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])->sum('amount');
    }
}
