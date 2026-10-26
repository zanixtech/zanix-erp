<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\Tenant;
use App\Updates\Releases;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('zanix:release:prepare {--all : Move every tenant to this release now (staging)} {--current= : The folder about to become current}')]
#[Description('During a deploy, before "current" moves: migrate the tenants this release will serve (those on no kept release, or all), then write the router\'s map so the others stay on their release (spec §4.8)')]
class PrepareReleaseTenants extends Command
{
    public function handle(Releases $releases): int
    {
        $current = $this->option('current') ?: $releases->ownDirectory();
        $failed = 0;

        foreach (Tenant::query()->lazyById() as $tenant) {
            if (! $this->option('all') && $releases->directoryOf($tenant, $current) !== null) {
                continue; // stays on its own release until it updates
            }
            if ($tenant->app_version === config('zanix.version') && ! $this->option('all')) {
                continue;
            }
            try {
                foreach ([['tenants:migrate', ['--tenants' => [$tenant->id], '--force' => true]], ['zanix:metadata:sync', ['--tenant' => [$tenant->id]]], ['zanix:accounting:setup', ['--tenant' => [$tenant->id]]]] as [$command, $options]) {
                    if ($this->callSilently($command, $options) !== 0) {
                        throw new \RuntimeException("{$command} failed");
                    }
                }
                $tenant->run(fn () => Setting::put(Setting::APP_VERSION, config('zanix.version')));
                $tenant->update(['app_version' => config('zanix.version')]);
                $this->components->task($tenant->name, fn () => true);
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->components->error("{$tenant->name} ({$tenant->id}): {$e->getMessage()}");
            }
        }

        $releases->writeMap($current);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
