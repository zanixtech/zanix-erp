<?php

namespace App\Updates;

use App\Models\Release;
use App\Models\Tenant;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Starts a tenant's update (spec §4.8) in the code of the release it moves
 * to: on the server, that release's artisan in the background (or waited
 * for, by the deadline task); without side-by-side releases, right here.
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

        $tenant->update(['updating_since' => now()->toIso8601String(), 'update_target' => $release->version]); // paused from now: the page says so at once
        $command = [self::php(), $this->releases->root().'/releases/'.$release->directory.'/artisan', 'zanix:tenant:update', $tenant->id, '--release='.$release->version, '--by='.($by ?? '')];
        if ($wait) {
            (new Process($command, null, null, null, 3600))->run();

            return;
        }
        Process::fromShellCommandline('nohup '.implode(' ', array_map('escapeshellarg', $command)).' > /dev/null 2>&1 &')->run();
    }

    /** The PHP command line (a web request's PHP_BINARY can be the LiteSpeed handler). */
    public static function php(): string
    {
        return config('zanix.php_cli') ?: (str_ends_with(PHP_BINARY, 'lsphp') ? dirname(PHP_BINARY).'/php' : PHP_BINARY);
    }
}
