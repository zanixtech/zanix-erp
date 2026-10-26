<?php

namespace App\Tenancy;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

/**
 * What a customer may do in their ERP given their status (spec §8.1–8.3):
 * trial and active customers work normally; read-only and cancelled ones can
 * sign in and look (and export) but not change anything; suspended ones are
 * locked out.
 */
class TenantAccess
{
    public function tenant(): ?Tenant
    {
        $tenant = tenant();

        return $tenant instanceof Tenant ? $tenant : null;
    }

    public function writable(): bool
    {
        $tenant = $this->tenant();

        return ! $tenant || in_array($tenant->status, [TenantStatus::Trial, TenantStatus::Active], true);
    }

    public function blocked(): bool
    {
        return $this->tenant()?->status === TenantStatus::Suspended;
    }

    /** Why nothing can be changed, and what to do. */
    public function message(): string
    {
        $tenant = $this->tenant();

        return match ($tenant?->status) {
            TenantStatus::Cancelled => __('Your Zanix subscription was cancelled: everything can be seen and exported, but not changed. The data is deleted on :date. Contact Zanix to continue.', ['date' => $tenant->delete_after?->toDateString()]),
            TenantStatus::Suspended => __('This Zanix account is suspended. Contact Zanix.').($tenant->status_reason ? ' '.$tenant->status_reason : ''),
            default => __('Zanix is read-only: :reason Everything can be seen, but not changed. Renew with Zanix to continue.', ['reason' => $tenant?->status_reason ?? '']),
        };
    }

    /** Refuses a change while the customer is read-only, saying why on screen too. */
    public function assertWritable(): void
    {
        if ($this->writable()) {
            return;
        }
        if (! app()->runningInConsole()) {
            Notification::make()->danger()->title($this->message())->persistent()->send();
        }
        throw ValidationException::withMessages(['access' => $this->message()]);
    }
}
