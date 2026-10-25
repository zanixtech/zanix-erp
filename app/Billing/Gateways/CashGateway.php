<?php

namespace App\Billing\Gateways;

/** Cash paid to the Zanix team, recorded in the owner portal (spec §8.4: the launch method). */
class CashGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'cash';
    }

    public function label(): string
    {
        return __('Cash');
    }

    public function recordedByHand(): bool
    {
        return true;
    }
}
