<?php

namespace Tests;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * For tests that create real tenants. The central database is rolled back
 * after each test; tenant databases (created outside that transaction) are
 * dropped explicitly. Test tenant databases use their own prefix
 * (ZANIX_TENANT_DB_PREFIX in phpunit.xml), so only they are touched.
 *
 * Speed: most tests provision the same default tenant. The first one in a
 * test process is provisioned in full and copied as a PostgreSQL template;
 * later ones get the tenant record and a clone of that database instead of
 * running every migration, the metadata sync and the chart of accounts again.
 * The template is made fresh in every run, so it can't go stale.
 */
abstract class TenantTestCase extends TestCase
{
    use RefreshDatabase;

    /**
     * Business tests live in the middle of December 2026: a new company has only the current
     * fiscal year, so dates like "last month" or "2026-03-01" must fall in it, whatever the real
     * date is. The clock runs on at its normal speed; travel() and travelTo() work as usual.
     */
    protected function setBusinessClock(): void
    {
        $real = new DateTimeImmutable;
        $shift = $real->setDate(2026, 12, 15)->getTimestamp() - $real->getTimestamp();
        // Made from a full date: building it from "now" would ask this clock again, without end.
        Carbon::setTestNow(fn () => Carbon::instance((new DateTimeImmutable)->modify("{$shift} seconds")));
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        DB::purge('tenant');
        $this->dropTestTenantDatabases();

        parent::tearDown();
    }

    /** The template database of this test process, once made. */
    private static ?string $template = null;

    /** Tests about provisioning itself provision in full; business tests opt in to clones. */
    protected bool $cloneDefaultTenant = false;

    protected function provisionTenant(string $subdomain = 'acme', array $overrides = []): Tenant
    {
        $default = $this->cloneDefaultTenant && $subdomain === 'acme' && $overrides === [];
        if ($default && self::$template) {
            return $this->cloneDefaultTenant();
        }

        $tenant = $this->provisionInFull($subdomain, $overrides);

        if ($default && ! self::$template) {
            $this->makeTemplate($tenant);
        }

        return $tenant;
    }

    private function cloneDefaultTenant(): Tenant
    {
        // The tenant record without its creation events (they would create and migrate a database).
        $tenant = Tenant::withoutEvents(fn () => Tenant::create([
            'id' => (string) Str::uuid(),
            'name' => 'Acme Trading',
            'status' => TenantStatus::Trial,
            'app_version' => config('zanix.version'),
            'trial_ends_at' => now()->addDays(config('zanix.trial_days')),
        ]));
        $tenant->domains()->create(['domain' => 'acme']);

        DB::connection('tenant_template')->statement(sprintf('CREATE DATABASE "%s" TEMPLATE "%s"', $tenant->database()->getName(), self::$template));

        return $tenant->load('domains');
    }

    private function makeTemplate(Tenant $tenant): void
    {
        $source = $tenant->database()->getName();
        // One name per test process slot (the prefix carries the parallel token), remade at the start of each run.
        $template = 'zanix_tpl_'.substr(md5(config('tenancy.database.prefix')), 0, 12);

        // PostgreSQL copies a database only while nobody is connected to it.
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        DB::purge('tenant');
        $connection = DB::connection('tenant_template');
        $connection->statement("DROP DATABASE IF EXISTS \"{$template}\" WITH (FORCE)");
        $connection->statement('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()', [$source]);
        $connection->statement(sprintf('CREATE DATABASE "%s" TEMPLATE "%s"', $template, $source));

        self::$template = $template;
        register_shutdown_function(function () use ($template) {
            try {
                DB::connection('tenant_template')->statement("DROP DATABASE IF EXISTS \"{$template}\" WITH (FORCE)");
            } catch (\Throwable) {
                // the run is over; a leftover template is dropped by the next run of this process
            }
        });
    }

    private function provisionInFull(string $subdomain, array $overrides): Tenant
    {
        return app(TenantProvisioner::class)->provision(new NewTenant(...array_merge([
            'subdomain' => $subdomain,
            'companyName' => 'Acme Trading',
            'adminName' => 'Acme Admin',
            'adminEmail' => 'admin@acme.test',
            'adminPassword' => 'correct-horse-battery',
        ], $overrides)));
    }

    protected function tenantDatabaseExists(string $name): bool
    {
        return DB::connection('tenant_template')
            ->table('pg_database')->where('datname', $name)->exists();
    }

    private function dropTestTenantDatabases(): void
    {
        $prefix = config('tenancy.database.prefix');
        $connection = DB::connection('tenant_template');

        $names = $connection->table('pg_database')
            ->where('datname', 'like', str_replace('_', '\_', $prefix).'%')
            ->pluck('datname');

        foreach ($names as $name) {
            $connection->statement("DROP DATABASE IF EXISTS \"{$name}\" WITH (FORCE)");
        }
    }
}
