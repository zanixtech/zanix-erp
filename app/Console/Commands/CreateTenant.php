<?php

namespace App\Console\Commands;

use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('zanix:tenant:create
    {subdomain? : Subdomain, e.g. "acme" for acme.<domain>}
    {--company= : Company name}
    {--admin-name= : Full name of the first admin}
    {--admin-email= : Email of the first admin (used to sign in)}
    {--admin-password= : Password of the first admin (min. 10 characters)}
    {--currency=IQD : Default currency of the first company}
    {--chart= : Chart of accounts: iraqi_unified or standard (default from ZANIX_DEFAULT_CHART)}')]
#[Description('Provision a new tenant: database, migrations, subdomain, first company and admin user')]
class CreateTenant extends Command
{
    public function handle(TenantProvisioner $provisioner): int
    {
        $data = new NewTenant(
            subdomain: $this->argument('subdomain') ?? text('Subdomain', required: true),
            companyName: $this->option('company') ?? text('Company name', required: true),
            adminName: $this->option('admin-name') ?? text('Admin full name', required: true),
            adminEmail: $this->option('admin-email') ?? text('Admin email', required: true),
            adminPassword: $this->option('admin-password') ?? password('Admin password (min. 10 characters)', required: true),
            currency: $this->option('currency'),
            chart: $this->option('chart'),
        );

        try {
            $tenant = $provisioner->provision($data);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->components->error("{$field}: {$message}");
                }
            }

            return self::FAILURE;
        }

        $this->components->info("Tenant \"{$tenant->name}\" is ready at {$tenant->url()}");
        $this->components->twoColumnDetail('Tenant ID', $tenant->id);
        $this->components->twoColumnDetail('Database', $tenant->database()->getName());
        $this->components->twoColumnDetail('Version', $tenant->app_version);

        return self::SUCCESS;
    }
}
