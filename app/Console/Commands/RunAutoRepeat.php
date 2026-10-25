<?php

namespace App\Console\Commands;

use App\Metadata\AutoRepeat\AutoRepeatRunner;
use App\Models\Tenant;
use App\Updates\Releases;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:auto-repeat {--tenant=* : Only these tenant IDs}')]
#[Description('Make the copies of recurring documents that are due')]
class RunAutoRepeat extends Command
{
    public function handle(AutoRepeatRunner $runner): int
    {
        app(Releases::class)->tenantsHere($this->option('tenant') ?: null)
            ->each(fn (Tenant $tenant) => $tenant->run(fn () => $runner->run()));

        return self::SUCCESS;
    }
}
