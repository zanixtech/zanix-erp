<?php

namespace App\Updates;

use App\Models\Release;
use App\Models\Tenant;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Releases side by side (spec §4.8). On the server every deploy keeps its own
 * folder (<root>/releases/<dir>) and "current" points to the newest. A tenant
 * runs the release of its app_version; the router at the top of
 * public/index.php reads <root>/shared/tenant-versions.json, written here, to
 * send each tenant on an older release to that release's code.
 *
 * Without ZANIX_RELEASES_ROOT (local, tests) there is one release and it
 * serves everyone.
 */
class Releases
{
    public const MAP = 'shared/tenant-versions.json';

    public function enabled(): bool
    {
        return ($root = $this->root()) !== null && is_dir($root.'/releases');
    }

    public function root(): ?string
    {
        return ($root = config('zanix.releases_root')) ? rtrim($root, '/') : null;
    }

    /** The folder of the code running now. */
    public function ownDirectory(): string
    {
        return basename(base_path());
    }

    public function currentDirectory(): ?string
    {
        $current = $this->enabled() ? realpath($this->root().'/current') : false;

        return $current ? basename($current) : null;
    }

    public function exists(?string $directory): bool
    {
        return $directory !== null && (! $this->enabled() || is_file($this->root().'/releases/'.$directory.'/artisan'));
    }

    /** The folder of the tenant's release, or null when that is "current" (or unknown, which current serves). */
    public function directoryOf(Tenant $tenant, ?string $current = null): ?string
    {
        $directory = Release::forVersion($tenant->app_version)?->directory;

        return $this->enabled() && $this->exists($directory) && $directory !== ($current ?? $this->currentDirectory()) ? $directory : null;
    }

    /** Whether this is the "current" release (central tasks run only there). */
    public function isCurrent(): bool
    {
        return ! $this->enabled() || $this->currentDirectory() === $this->ownDirectory();
    }

    /** The queue an older release's worker listens on. */
    public static function queue(string $directory): string
    {
        return 'release-'.$directory;
    }

    /**
     * A queued job for a tenant on another release goes to that release's
     * queue, so its own code runs it. True when the job was passed on.
     */
    public function passOn(Job $job, string $connection): bool
    {
        $tenantId = $job->payload()['tenant_id'] ?? null;
        $tenant = $tenantId && $this->enabled() ? Tenant::query()->find($tenantId) : null;
        if (! $tenant || $this->servesHere($tenant)) {
            return false;
        }
        $directory = $this->directoryOf($tenant) ?? $this->currentDirectory();
        app('queue')->connection($connection)->pushRaw($job->getRawBody(), self::queue($directory));
        $job->delete();

        return true;
    }

    /** Whether this code serves the tenant: scheduled tasks and queued jobs leave other releases' tenants to them. */
    public function servesHere(Tenant $tenant): bool
    {
        return ! $this->enabled() || ($this->directoryOf($tenant) ?? $this->currentDirectory()) === $this->ownDirectory();
    }

    /** @return Collection<int, Tenant> the tenants this code serves */
    public function tenantsHere(?array $ids = null): Collection
    {
        return Tenant::query()->when($ids, fn ($q) => $q->whereIn('id', $ids))->get()->filter(fn (Tenant $t) => $this->servesHere($t))->values();
    }

    /** Rewrites the router's map. $current: the folder about to become current (during a deploy). */
    public function writeMap(?string $current = null): void
    {
        if (! $this->enabled()) {
            return;
        }
        $hosts = $tenants = [];
        foreach (Tenant::query()->with('domains')->get() as $tenant) {
            if ($directory = $this->directoryOf($tenant, $current)) {
                $tenants[$tenant->id] = $directory;
                foreach ($tenant->domains as $domain) {
                    $hosts[strtolower(str_contains($domain->domain, '.') ? $domain->domain : $domain->domain.'.'.config('zanix.domain'))] = $directory;
                }
            }
        }
        $path = $this->root().'/'.self::MAP;
        $tmp = $path.'.'.getmypid();
        file_put_contents($tmp, json_encode(['hosts' => $hosts, 'tenants' => $tenants], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($tmp, $path);
    }

    /** @return list<string> release folders some tenant still runs (a deploy never removes them) */
    public function inUse(): array
    {
        $versions = Tenant::query()->whereNotNull('app_version')->distinct()->pluck('app_version');

        return Release::query()->whereIn('version', $versions)->whereNotNull('directory')->pluck('directory')->all();
    }

    /**
     * The update a tenant is offered: the newest published release after its
     * own, mandatory if any release it skips is, with the earliest deadline;
     * "waiting" lists every release it hasn't had yet, oldest first.
     *
     * @return array{release: Release, waiting: Collection<int, Release>, mandatory: bool, deadline: ?Carbon}|null
     */
    public function pendingFor(Tenant $tenant): ?array
    {
        $own = Release::forVersion($tenant->app_version);
        $newer = Release::query()->published()->where('id', '>', $own->id ?? 0)->where('version', '!=', (string) $tenant->app_version)
            ->orderBy('id')->get()->filter(fn (Release $r) => $this->exists($r->directory) || ! $this->enabled());
        if ($newer->isEmpty()) {
            return null;
        }
        $mandatory = $newer->where('is_mandatory', true);

        // Updating always goes straight to the newest; the ones in between come with it.
        return ['release' => $newer->last(), 'waiting' => $newer->values(), 'mandatory' => $mandatory->isNotEmpty(), 'deadline' => $mandatory->pluck('deadline_at')->filter()->min()];
    }
}
