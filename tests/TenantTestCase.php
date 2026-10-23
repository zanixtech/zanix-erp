<?php

namespace Tests;

use App\Models\Tenant;
use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * For tests that create real tenants. The central database is rolled back
 * after each test; tenant databases (created outside that transaction) are
 * dropped explicitly. Test tenant databases use their own prefix
 * (ZANIX_TENANT_DB_PREFIX in phpunit.xml), so only they are touched.
 */
abstract class TenantTestCase extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        DB::purge('tenant');
        $this->dropTestTenantDatabases();

        parent::tearDown();
    }

    protected function provisionTenant(string $subdomain = 'acme', array $overrides = []): Tenant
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
