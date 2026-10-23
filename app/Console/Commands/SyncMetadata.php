<?php

namespace App\Console\Commands;

use App\Metadata\MetadataSync;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('zanix:metadata:sync {--tenant=* : Only these tenant IDs}')]
#[Description('Write the code-defined doc types and fields into every tenant (run after tenants:migrate)')]
class SyncMetadata extends Command
{
    public function handle(MetadataSync $sync): int
    {
        $failed = 0;

        Tenant::query()
            ->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->lazyById()
            ->each(function (Tenant $tenant) use ($sync, &$failed) {
                try {
                    $tenant->run(fn () => $sync->sync());
                    $this->components->task($tenant->name, fn () => true);
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                    $this->components->error("{$tenant->name} ({$tenant->id}): {$e->getMessage()}");
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
