<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Updates\UpdateLauncher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

#[Signature('zanix:updates:run-requested')]
#[Description('Every minute: run the updates customers asked for (paused, with a target release), one at a time (spec §4.8)')]
class RunRequestedUpdates extends Command
{
    public function handle(UpdateLauncher $launcher): int
    {
        foreach (Tenant::query()->lazyById() as $tenant) {
            if (! $tenant->updating_since || ! $tenant->update_target) {
                continue;
            }
            $lock = Cache::lock('zanix-update-'.$tenant->id, 3600);
            if (! $lock->get()) {
                continue; // running already
            }
            $lock->release();
            try {
                $launcher->run($tenant);
                $this->components->task($tenant->name.' → '.$tenant->update_target, fn () => true);
            } catch (Throwable $e) {
                report($e);
                $this->components->error("{$tenant->name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
