<?php

namespace App\Billing;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A customer's status over time (spec §8.1–8.3): a 14-day trial, then
 * read-only; paid until a date, then one day of grace, then read-only;
 * suspended by Zanix staff (reversible); cancelled, kept 30 days, then
 * deleted with a final backup.
 */
class Lifecycle
{
    public const GRACE_DAYS = 1;

    public const KEEP_CANCELLED_DAYS = 30;

    /** What the dates say a trial, active or read-only customer should be now (suspended and cancelled stay as they are). */
    public function expected(Tenant $tenant): TenantStatus
    {
        if (in_array($tenant->status, [TenantStatus::Suspended, TenantStatus::Cancelled], true)) {
            return $tenant->status;
        }
        $today = now()->toDateString();
        if ($tenant->paid_until && Carbon::parse($tenant->paid_until)->addDays(self::GRACE_DAYS)->toDateString() >= $today) {
            return TenantStatus::Active;
        }
        if (! $tenant->paid_until && $tenant->trial_ends_at && $tenant->trial_ends_at->isFuture()) {
            return TenantStatus::Trial;
        }

        return TenantStatus::ReadOnly;
    }

    /** Brings the status in line with the dates (not for suspended or cancelled customers); true when it changed. */
    public function refresh(Tenant $tenant): bool
    {
        if (in_array($tenant->status, [TenantStatus::Suspended, TenantStatus::Cancelled], true)) {
            return false;
        }
        $before = [$tenant->status, $tenant->status_reason];
        $this->settle($tenant);

        return $before !== [$tenant->status, $tenant->status_reason];
    }

    /** Sets the status the dates call for, with its reason. */
    private function settle(Tenant $tenant): void
    {
        $tenant->status = TenantStatus::ReadOnly; // not suspended or cancelled any more: the dates decide
        $status = $this->expected($tenant);
        $reason = match (true) {
            $status !== TenantStatus::ReadOnly => null,
            (bool) $tenant->paid_until => __('The subscription ended on :date and hasn\'t been renewed.', ['date' => Carbon::parse($tenant->paid_until)->toDateString()]),
            default => __('The free trial ended on :date.', ['date' => $tenant->trial_ends_at?->toDateString()]),
        };
        $tenant->forceFill(['status' => $status, 'status_reason' => $reason])->save();
    }

    public function extendTrial(Tenant $tenant, int $days): void
    {
        $from = $tenant->trial_ends_at && $tenant->trial_ends_at->isFuture() ? $tenant->trial_ends_at : now();
        $tenant->forceFill(['trial_ends_at' => $from->copy()->addDays($days)])->save();
        $this->refresh($tenant);
    }

    public function paidUntil(Tenant $tenant, string $date): void
    {
        $tenant->forceFill(['paid_until' => Carbon::parse($date)->toDateString()])->save();
        $this->refresh($tenant);
    }

    public function suspend(Tenant $tenant, string $reason): void
    {
        $tenant->forceFill(['status' => TenantStatus::Suspended, 'status_reason' => trim($reason)])->save();
    }

    public function resume(Tenant $tenant): void
    {
        $this->expect($tenant, TenantStatus::Suspended);
        $this->settle($tenant);
    }

    public function cancel(Tenant $tenant): void
    {
        $tenant->forceFill(['status' => TenantStatus::Cancelled, 'cancelled_at' => now(), 'delete_after' => now()->addDays(self::KEEP_CANCELLED_DAYS)->toDateString(),
            'status_reason' => __('Cancelled on :date; the data is deleted on :delete.', ['date' => now()->toDateString(), 'delete' => now()->addDays(self::KEEP_CANCELLED_DAYS)->toDateString()])])->save();
    }

    public function undoCancel(Tenant $tenant): void
    {
        $this->expect($tenant, TenantStatus::Cancelled);
        $tenant->forceFill(['cancelled_at' => null, 'delete_after' => null]);
        $this->settle($tenant);
    }

    /** Deleted for good, after a final backup (kept 90 days). */
    public function delete(Tenant $tenant, ?string $by = null): object
    {
        $backup = app(Backups::class)->make($tenant, 'deleted', $by);
        $tenant->delete();

        return $backup;
    }

    private function expect(Tenant $tenant, TenantStatus $status): void
    {
        if ($tenant->status !== $status) {
            throw ValidationException::withMessages(['status' => __('This customer isn\'t :status.', ['status' => __(str($status->value)->headline()->toString())])]);
        }
    }
}
