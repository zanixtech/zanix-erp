<?php

namespace App\Console\Commands;

use App\Billing\Backups;
use App\Billing\Lifecycle;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('zanix:billing:daily')]
#[Description('Customers\' statuses from their dates (trial over, unpaid: read-only), cancelled customers deleted after 30 days with a final backup, and backups older than 90 days removed')]
class BillingDaily extends Command
{
    public function handle(Lifecycle $lifecycle, Backups $backups): int
    {
        foreach (Tenant::query()->lazyById() as $tenant) {
            try {
                if ($tenant->status === TenantStatus::Cancelled && $tenant->delete_after && $tenant->delete_after->isPast() && ! $tenant->delete_after->isToday()) {
                    $lifecycle->delete($tenant, 'Zanix (30 days after cancelling)');
                    $this->info("Deleted {$tenant->id} (cancelled on {$tenant->cancelled_at?->toDateString()}).");

                    continue;
                }
                if ($lifecycle->refresh($tenant)) {
                    $this->info("{$tenant->id} is now {$tenant->status->value}.");
                }
            } catch (Throwable $e) {
                // One customer must not stop the others.
                Log::error('Daily billing failed for a customer', ['tenant' => $tenant->id, 'exception' => $e]);
            }
        }
        $purged = $backups->purge();
        $purged && $this->info("{$purged} old backups removed.");

        return self::SUCCESS;
    }
}
