<?php

namespace App\Console\Commands;

use App\Models\Release;
use App\Models\Tenant;
use App\Updates\TenantUpdater;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:tenant:update {tenant : Tenant ID} {--release= : Version to move to (default: this code\'s)} {--by= : Who asked, for the backup record}')]
#[Description('Move one tenant to a release: backup, migrations, health check; restored if anything fails (spec §4.8). Run with the code of that release.')]
class UpdateTenant extends Command
{
    public function handle(TenantUpdater $updater): int
    {
        $tenant = Tenant::query()->findOrFail($this->argument('tenant'));
        $release = Release::query()->where('version', $this->option('release') ?: config('zanix.version'))->firstOrFail();

        $ok = $updater->update($tenant, $release, $this->option('by') ?: null);
        $ok ? $this->components->info("{$tenant->name} now runs {$release->version}.") : $this->components->error("{$tenant->name} stays on {$tenant->fresh()->app_version}; see the log.");

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
