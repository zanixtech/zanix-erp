<?php

namespace App\Console\Commands;

use App\Metadata\AutoRepeat\AutoRepeatRunner;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:auto-repeat {--tenant=* : Only these tenant IDs}')]
#[Description('Make the copies of recurring documents that are due')]
class RunAutoRepeat extends Command
{
    public function handle(AutoRepeatRunner $runner): int
    {
        Tenant::query()->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))->lazyById()
            ->each(fn (Tenant $tenant) => $tenant->run(fn () => $runner->run()));

        return self::SUCCESS;
    }
}
