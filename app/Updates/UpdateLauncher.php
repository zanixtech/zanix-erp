<?php

namespace App\Updates;

use App\Models\Release;
use App\Models\Tenant;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Starts a tenant's update (spec §4.8). On the server a request only pauses
 * the tenant and records the target: zanix:updates:run-requested (every
 * minute, from cron) runs it with the code of that release, because the web
 * server stops processes a request starts. The deadline task runs it at
 * once. Without side-by-side releases it runs right here.
 */
class UpdateLauncher
{
    public function __construct(private readonly Releases $releases) {}

    public function start(Tenant $tenant, Release $release, ?string $by = null, bool $wait = false): void
    {
        if ($tenant->updating_since) {
            throw new RuntimeException(__(':customer is already being updated.', ['customer' => $tenant->name]));
        }
        if ($release->version === $tenant->app_version) {
            throw new RuntimeException(__(':customer already runs :version.', ['customer' => $tenant->name, 'version' => $release->version]));
        }

        if (! $this->releases->enabled()) {
            app(TenantUpdater::class)->update($tenant, $release, $by);

            return;
        }
        if (! $this->releases->exists($release->directory)) {
            throw new RuntimeException(__('The code of :version is no longer on the server, so nobody can move to it. Publish a newer release.', ['version' => $release->version]));
        }

        $tenant->update(['updating_since' => now()->toIso8601String(), 'update_target' => $release->version, 'update_by' => $by,
            'update_step' => null, 'update_step_at' => null]); // paused from now: the page says so at once
        if ($wait) {
            $this->run($tenant->refresh());
        }
    }

    /** Runs a requested update in its release's code and waits for it (from the console). */
    public function run(Tenant $tenant): void
    {
        $release = Release::forVersion($tenant->update_target);
        if (! $release || ! $this->releases->exists($release->directory)) {
            $tenant->update(['updating_since' => null, 'update_target' => null, 'update_by' => null]); // nothing to move to: unpause

            return;
        }
        (new Process([self::php(), $this->releases->root().'/releases/'.$release->directory.'/artisan', 'zanix:tenant:update', $tenant->id,
            '--release='.$release->version, '--by='.($tenant->update_by ?? '')], null, null, null, 3600))->run();
    }

    /** The PHP command line (a web request's PHP_BINARY can be the LiteSpeed handler). */
    public static function php(): string
    {
        return config('zanix.php_cli') ?: (str_ends_with(PHP_BINARY, 'lsphp') ? dirname(PHP_BINARY).'/php' : PHP_BINARY);
    }
}
