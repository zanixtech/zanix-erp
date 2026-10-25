<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Updates\Releases;
use App\Updates\UpdateLauncher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('zanix:updates:apply-mandatory')]
#[Description('Update the tenants whose mandatory update is past its deadline, one at a time (spec §4.8)')]
class ApplyMandatoryUpdates extends Command
{
    public function handle(Releases $releases, UpdateLauncher $launcher): int
    {
        foreach (Tenant::query()->lazyById() as $tenant) {
            $pending = $releases->pendingFor($tenant);
            if (! $pending || ! $pending['mandatory'] || ! $pending['deadline']?->isPast() || $tenant->updating_since) {
                continue;
            }
            try {
                $launcher->start($tenant, $pending['release'], 'deadline', wait: true);
                $this->components->task("{$tenant->name} → {$pending['release']->version}", fn () => true);
            } catch (Throwable $e) {
                report($e);
                $this->components->error("{$tenant->name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
