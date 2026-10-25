<?php

namespace Tests\Feature\Tenancy;

use App\Enums\TenantStatus;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TenantTestCase;

class TenantProvisioningTest extends TenantTestCase
{
    public function test_it_provisions_a_complete_tenant(): void
    {
        $tenant = $this->provisionTenant('acme');

        $this->assertSame('acme', $tenant->subdomain());
        $this->assertSame(TenantStatus::Trial, $tenant->status);
        $this->assertSame(config('zanix.version'), $tenant->app_version);
        $this->assertTrue($tenant->trial_ends_at->isSameDay(now()->addDays(14)));
        $this->assertSame('http://acme.zanix.test/', $tenant->url());
        $this->assertTrue($this->tenantDatabaseExists($tenant->database()->getName()));

        $tenant->run(function () {
            $admin = User::sole();
            $this->assertSame('admin@acme.test', $admin->email);
            $this->assertTrue($admin->is_admin);
            $this->assertTrue(Hash::check('correct-horse-battery', $admin->password));

            $company = Company::sole();
            $this->assertSame('Acme Trading', $company->name);
            $this->assertSame('AT', $company->abbreviation);
            $this->assertSame('IQD', $company->defaultCurrency->code);
            $this->assertEqualsCanonicalizing(['IQD', 'USD'], Currency::query()->where('is_enabled', true)->pluck('code')->all());

            $this->assertSame(config('zanix.version'), Setting::get(Setting::APP_VERSION));
        });
    }

    public function test_each_tenant_gets_its_own_database(): void
    {
        $acme = $this->provisionTenant('acme');
        $other = $this->provisionTenant('other', ['companyName' => 'Other Co', 'adminEmail' => 'boss@other.test']);

        $this->assertNotSame($acme->database()->getName(), $other->database()->getName());
        $this->assertSame(['admin@acme.test'], $acme->run(fn () => User::pluck('email')->all()));
        $this->assertSame(['boss@other.test'], $other->run(fn () => User::pluck('email')->all()));
    }

    public function test_input_is_cleaned_before_provisioning(): void
    {
        $tenant = $this->provisionTenant('  ACME٢ ', ['adminEmail' => ' Admin@Acme.TEST ']);

        $this->assertSame('acme2', $tenant->subdomain());
        $this->assertSame(['admin@acme.test'], $tenant->run(fn () => User::pluck('email')->all()));
    }

    public function test_reserved_subdomains_are_rejected_with_a_clear_message(): void
    {
        $this->assertProvisioningFails('www', 'subdomain', 'The subdomain "www" is reserved by Zanix. Choose another one, for example your company name.');
    }

    public function test_invalid_subdomains_are_rejected(): void
    {
        foreach (['-acme', 'acme-', 'ac', 'ac_me', 'acme.co'] as $subdomain) {
            $this->assertProvisioningFails($subdomain, 'subdomain');
        }
    }

    public function test_an_unknown_chart_of_accounts_is_rejected(): void
    {
        try {
            $this->provisionTenant('rwanga', ['chart' => 'made_up']);
            $this->fail('An unknown chart should be refused.');
        } catch (ValidationException $e) {
            $this->assertSame('There is no chart of accounts called "made_up". Choose one of: iraqi_unified, standard.', $e->errors()['chart'][0]);
        }
        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_a_taken_subdomain_is_rejected(): void
    {
        $this->provisionTenant('acme');

        $this->assertProvisioningFails('acme', 'subdomain', 'The subdomain "acme" is already used by another company. Choose another one.');
    }

    public function test_a_failed_step_removes_everything_created_so_far(): void
    {
        User::creating(fn () => throw new RuntimeException('Simulated failure while creating the admin user'));

        try {
            $this->provisionTenant('acme');
            $this->fail('Provisioning should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure while creating the admin user', $e->getMessage());
        }

        $this->assertSame(0, Tenant::count());
        $this->assertSame([], DB::connection('tenant_template')->table('pg_database')
            ->where('datname', 'like', str_replace('_', '\_', config('tenancy.database.prefix')).'%')
            ->pluck('datname')->all());
    }

    private function assertProvisioningFails(string $subdomain, string $field, ?string $message = null): void
    {
        try {
            $this->provisionTenant($subdomain, ['adminEmail' => 'x@'.uniqid().'.test']);
            $this->fail("Provisioning \"{$subdomain}\" should have failed.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), "No error on {$field} for \"{$subdomain}\"");

            if ($message) {
                $this->assertSame($message, $e->errors()[$field][0]);
            }
        }
    }
}
