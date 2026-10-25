<?php

namespace App\Billing\Gateways;

/**
 * A way a customer pays Zanix (spec §8.4). Cash is recorded by the Zanix team;
 * card and wallet gateways (FIB, FastPay, ZainCash, AsiaPay, NassPay) plug in
 * here later without changes elsewhere: they record their payments through
 * App\Billing\Payments like cash does.
 */
interface PaymentGateway
{
    /** Stored on each payment, e.g. "cash", "fib". */
    public function key(): string;

    public function label(): string;

    /** True when the Zanix team records it by hand in the owner portal. */
    public function recordedByHand(): bool;
}
