<?php

namespace App\Tenancy;

use App\Accounting\ChartOfAccounts;
use App\Enums\TenantStatus;
use App\Metadata\MetadataSync;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Setup\CompanySetup;
use App\Setup\SetupWizard;
use App\Support\CurrencyCatalog;
use App\Support\Digits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Creates a tenant end to end (spec §4.1): landlord record, database,
 * migrations, subdomain, first company and admin user, and the version it
 * runs. If any step fails, everything created so far is removed again.
 */
class TenantProvisioner
{
    /** $reservedAllowed: Zanix's own tenants (the demo) may use a reserved address; customers never. */
    /**
     * @param  (callable(Company): void)|null  $prepareCompany  runs before the standard company setup, e.g. the ERPNext
     *                                                          migration installing the customer's own chart (spec §9.4)
     */
    public function provision(NewTenant $data, bool $reservedAllowed = false, ?callable $prepareCompany = null): Tenant
    {
        $data = $this->validate($data, $reservedAllowed);

        $tenant = null;

        try {
            // TenantCreated runs CreateDatabase + MigrateDatabase (TenancyServiceProvider).
            $tenant = Tenant::create([
                'name' => $data->companyName,
                'status' => TenantStatus::Trial,
                'app_version' => config('zanix.version'),
                'trial_ends_at' => now()->addDays(config('zanix.trial_days')),
            ]);

            $tenant->domains()->create(['domain' => $data->subdomain]);

            $tenant->run(function () use ($data, $prepareCompany) {
                Setting::put(Setting::APP_VERSION, config('zanix.version'));
                Setting::put(SetupWizard::PENDING, true); // the administrator finishes setup first (spec §5.1)
                app(MetadataSync::class)->sync();

                $currency = Currency::query()->where('code', $data->currency)->firstOrFail();
                $currency->update(['is_enabled' => true]);

                $company = Company::create([
                    'name' => $data->companyName,
                    'abbreviation' => $this->abbreviation($data->companyName),
                    'default_currency_id' => $currency->id,
                ]);

                if ($prepareCompany) {
                    $prepareCompany($company);
                }
                app(CompanySetup::class)->forCompany($company, $data->chart);

                User::create([
                    'name' => $data->adminName,
                    'email' => $data->adminEmail,
                    'password' => $data->adminPassword,
                    'locale' => $data->locale,
                    'default_company_id' => $company->id,
                    'is_admin' => true,
                    'email_verified_at' => now(),
                ]);
            });
        } catch (Throwable $e) {
            Log::error('Tenant provisioning failed; rolling back.', [
                'subdomain' => $data->subdomain,
                'exception' => $e,
            ]);

            // Close the tenant connection first: PostgreSQL refuses to drop a
            // database that still has an open session.
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            DB::purge('tenant');

            // Deleting the tenant fires TenantDeleted -> DeleteDatabase.
            $tenant?->delete();

            throw $e;
        }

        return $tenant->load('domains');
    }

    private function validate(NewTenant $data, bool $reservedAllowed = false): NewTenant
    {
        $data = new NewTenant(...Digits::normalize([
            'subdomain' => Str::lower(trim($data->subdomain)),
            'companyName' => trim($data->companyName),
            'adminName' => trim($data->adminName),
            'adminEmail' => Str::lower(trim($data->adminEmail)),
            'adminPassword' => $data->adminPassword,
            'currency' => Str::upper($data->currency),
            'locale' => $data->locale,
            'chart' => $data->chart ?: config('zanix.default_chart'),
        ]));

        Validator::make((array) $data, [
            'subdomain' => [
                'required', 'min:3', 'max:40',
                'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/',
                Rule::notIn($reservedAllowed ? [] : config('zanix.reserved_subdomains')),
                Rule::unique('central.domains', 'domain'),
            ],
            'companyName' => ['required', 'max:140'],
            'adminName' => ['required', 'max:140'],
            'adminEmail' => ['required', 'email', 'max:190'],
            'adminPassword' => ['required', 'min:10'],
            'currency' => ['required', Rule::in(CurrencyCatalog::activeCodes())],
            'locale' => ['required', 'max:10'],
            'chart' => ['required', Rule::in(array_keys(ChartOfAccounts::templates()))],
        ], [
            'subdomain.regex' => __('The subdomain may only contain lowercase letters (a-z), digits and hyphens, and cannot start or end with a hyphen. Example: "zanix-trading".'),
            'subdomain.not_in' => __('The subdomain ":input" is reserved by Zanix. Choose another one, for example your company name.'),
            'currency.in' => __('":input" is not a currency code in use today. Use a three-letter ISO code, for example IQD or USD.'),
            'chart.in' => __('There is no chart of accounts called ":input". Choose one of: :charts.', ['charts' => implode(', ', array_keys(ChartOfAccounts::templates()))]),
            'subdomain.unique' => __('The subdomain ":input" is already used by another company. Choose another one.'),
        ])->validate();

        return $data;
    }

    private function abbreviation(string $name): string
    {
        $initials = collect(preg_split('/\s+/u', $name))
            ->filter()
            ->map(fn (string $word) => mb_substr($word, 0, 1))
            ->implode('');

        return mb_strtoupper(mb_substr($initials ?: $name, 0, 10));
    }
}
