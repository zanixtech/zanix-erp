<?php

namespace App\Console\Commands;

use App\ErpNext\Check;
use App\ErpNext\CompanyStructure;
use App\ErpNext\History;
use App\ErpNext\ImportReport;
use App\ErpNext\Ledgers;
use App\ErpNext\Links;
use App\ErpNext\Masters;
use App\ErpNext\RowLinks;
use App\ErpNext\Source;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Setup\SetupWizard;
use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

#[Signature('zanix:erpnext:import
    {subdomain : The new customer\'s address, e.g. sofia}
    {--database= : The MariaDB database holding a restored copy of their ERPNext}
    {--host=127.0.0.1} {--port=3306} {--username=root} {--password=}
    {--company= : The ERPNext company to bring over, when there are several}
    {--admin-name= : The administrator\'s name (new customer only)}
    {--admin-email= : The administrator\'s email (new customer only)}
    {--admin-password= : The administrator\'s first password (new customer only)}
    {--locale=ckb : The administrator\'s language}
    {--connection= : A configured database connection to read instead of --database (tests)}')]
#[Description('Move an ERPNext company to a new Zanix customer: its chart, masters and every submitted document with ERPNext\'s own accounting and stock entries (spec §9.4)')]
class ImportErpNext extends Command
{
    public const SETTING = 'erpnext_import';

    private bool $checked = false;

    private ?Check $checkReport = null;

    public function handle(TenantProvisioner $provisioner): int
    {
        ini_set('memory_limit', '2G'); // a company's whole history passes through
        if (! $this->option('database') && ! $this->option('connection')) {
            $this->error('Say which database holds the ERPNext copy with --database.');

            return self::FAILURE;
        }

        try {
            $source = $this->option('connection')
                ? new Source(DB::connection($this->option('connection')), $this->option('company'))
                : Source::connect($this->option('database'), $this->option('host'), (int) $this->option('port'), $this->option('username'), (string) $this->option('password'), $this->option('company'));
            $erp = $source->companyRow();
        } catch (Throwable $e) {
            $this->error('Can\'t read the ERPNext copy: '.$e->getMessage());

            return self::FAILURE;
        }
        $versions = $source->versions();
        $this->info("ERPNext {$versions['erpnext']} (Frappe {$versions['frappe']}), company \"{$erp->name}\" ({$erp->default_currency}).");
        if (! preg_match('/^1[56]\./', (string) ($versions['erpnext'] ?? ''))) {
            $this->warn('This tool is made for ERPNext 15 and 16; check the result carefully.');
        }

        $report = new ImportReport;
        $links = new Links;
        $subdomain = Str::lower($this->argument('subdomain'));
        $tenant = Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', $subdomain))->first();

        if ($tenant) {
            // Only a customer this tool made, and only to finish or repeat the same company: never mix two ERPNext companies.
            $made = $tenant->run(fn () => DB::table('erpnext_links')->where('doctype', 'Company')->value('erpnext_name'));
            if ($made !== $erp->name) {
                $this->error($made ? "{$subdomain} was made from ERPNext company \"{$made}\", not \"{$erp->name}\"." : "{$subdomain} already exists and wasn't made by this tool. Choose a new address.");

                return self::FAILURE;
            }
            $this->info("Continuing {$subdomain}: what was already brought over is kept, the rest is added.");
        } else {
            foreach (['admin-name', 'admin-email', 'admin-password'] as $option) {
                if (! $this->option($option)) {
                    $this->error("A new customer needs --{$option}.");

                    return self::FAILURE;
                }
            }
            $this->info("Making {$subdomain} with ERPNext's chart of accounts, cost centres, fiscal years and warehouses…");
            $tenant = $provisioner->provision(new NewTenant(
                subdomain: $subdomain, companyName: $erp->company_name ?: $erp->name, adminName: $this->option('admin-name'),
                adminEmail: $this->option('admin-email'), adminPassword: $this->option('admin-password'), currency: $erp->default_currency, locale: $this->option('locale'),
            ), prepareCompany: fn (Company $company) => (new CompanyStructure($source, $links, $report))->import($company));
        }

        $this->info('Bringing over payment methods, items, prices, customers, suppliers and batches…');
        $tenant->run(function () use ($source, $links, $report) {
            $company = Company::query()->findOrFail(DB::table('erpnext_links')->where('doctype', 'Company')->value('zanix_id'));
            $admin = User::query()->where('is_admin', true)->orderBy('id')->firstOrFail();
            (new Masters($source, $links, $report, app(DocumentService::class)))->import($company, $admin);

            $this->info('Bringing over every submitted document with its accounting and stock entries…');
            $history = new History($source, $links, $report);
            $history->import($company);
            (new Ledgers($source, $links, $report, $history))->import($company);
            RowLinks::fill();

            $check = new Check($source, $links);
            $this->checked = $check->run();
            $this->checkReport = $check;

            Setting::put(SetupWizard::PENDING, false); // the company comes set up from ERPNext
            Setting::put(self::SETTING, ['at' => now()->toIso8601String(), 'database' => $this->option('database') ?: $this->option('connection'), 'company' => $source->companyRow()->name,
                'versions' => $source->versions(), 'counts' => $report->counts, 'skipped' => array_map('count', $report->skipped), 'balances_match' => $this->checked]);
        });

        $this->newLine();
        $this->table(['Brought over', 'Count'], collect($report->counts)->map(fn ($n, $what) => [$what, $n])->values()->all());
        foreach ($report->skipped as $reason => $records) {
            $this->warn(count($records).' × '.$reason);
            foreach (array_slice($records, 0, 5) as $record) {
                $this->line('   '.$record);
            }
            if (count($records) > 5) {
                $this->line('   …');
            }
        }
        $this->newLine();
        $compared = collect($this->checkReport->compared)->map(fn ($n, $what) => "{$n} {$what}")->implode(', ');
        if ($this->checked) {
            $this->info("✓ The books match ERPNext: {$compared}.");
        } else {
            $this->error(count($this->checkReport->differences).' differences from ERPNext (compared '.$compared.'):');
            foreach (array_slice($this->checkReport->differences, 0, 30) as $difference) {
                $this->line('   '.$difference);
            }
        }
        foreach ($this->checkReport->notes as $note) {
            $this->warn('   '.$note);
        }
        $this->info("Done: {$tenant->url('login')}");

        return self::SUCCESS;
    }
}
