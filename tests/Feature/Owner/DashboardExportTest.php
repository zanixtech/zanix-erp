<?php

namespace Tests\Feature\Owner;

use App\Enums\TenantStatus;
use App\Filament\App\Pages\DataExportPage;
use App\Filament\Owner\Widgets\CustomerStats;
use App\Filament\Owner\Widgets\SignupsChart;
use App\Filament\Owner\Widgets\TrialsEnding;
use App\Jobs\ExportTenantData;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Permissions\UserManager;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;
use ZipArchive;

class DashboardExportTest extends MetadataTestCase
{
    public function test_a_full_export_has_every_record_the_users_without_secrets_and_the_files_even_when_read_only(): void
    {
        Storage::fake('local');
        app(DocumentService::class)->create(DocType::named('customer'), ['name' => 'C-JAFF', 'customer_name' => 'جاف هۆم',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin);
        Storage::disk('local')->put('attachments/contract.pdf', '%PDF-1.4 test');
        DB::table('attachments')->insert(['doc_type_id' => DocType::named('company')->id, 'document_id' => $this->company->id, 'path' => 'attachments/contract.pdf',
            'file_name' => 'contract.pdf', 'mime_type' => 'application/pdf', 'size' => 13, 'created_at' => now(), 'updated_at' => now()]);
        $this->tenant->forceFill(['status' => TenantStatus::Cancelled, 'delete_after' => now()->addDays(30)])->save(); // they can still export

        (new ExportTenantData($this->tenant->id, $this->admin->id))->handle();

        $exports = (new DataExportPage)->exports();
        $this->assertCount(1, $exports);
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path('exports/'.$exports[0]['name']));
        $this->assertStringContainsString('جاف هۆم', $zip->getFromName('records/customer.csv'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $zip->getFromName('records/customer.csv'), 'Excel reads Kurdish');
        $users = $zip->getFromName('users.csv');
        $this->assertStringContainsString($this->admin->email, $users);
        $this->assertStringNotContainsString('password', strtolower(strtok($users, "\n")), 'No passwords');
        $this->assertNotFalse($zip->locateName('files/company/'.$this->company->id.'/'.DB::table('attachments')->value('id').'-contract.pdf'));
        $this->assertNotFalse($zip->getFromName('lines/sales_invoice_item.csv'));
        $this->assertStringContainsString('Zanix ERP full data export', $zip->getFromName('README.txt'));
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->admin->id)->count(), 'Told when it is ready');

        $this->get($exports[0]['url'])->assertOk()->assertDownload($exports[0]['name']);
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $this->tenant->forceFill(['status' => TenantStatus::Active])->save();
        $this->actingAs($clerk)->get($exports[0]['url'])->assertForbidden();
    }

    public function test_preparing_an_export_runs_in_the_background(): void
    {
        Queue::fake();
        Livewire::test(DataExportPage::class)->call('prepare')->assertNotified();
        Queue::assertPushed(ExportTenantData::class, fn ($job) => $job->tenantId === $this->tenant->id && $job->userId === $this->admin->id);
    }

    public function test_the_owner_dashboard_counts_customers_and_revenue(): void
    {
        $plan = Plan::query()->create(['name' => 'Business', 'monthly_price' => 49, 'yearly_price' => 480, 'storage_mb' => 1024, 'modules' => array_keys(Plan::OPTIONAL_MODULES)]);
        $this->tenant->forceFill(['status' => TenantStatus::Active, 'plan_id' => $plan->id, 'billing_cycle' => 'yearly', 'paid_until' => now()->addYear()])->save();
        tenancy()->end();
        Filament::setCurrentPanel('owner');
        $this->actingAs(OwnerUser::factory()->create(), 'owner');

        Livewire::test(CustomerStats::class)->assertSee('Active customers')->assertSee('$40.00');
        Livewire::test(TrialsEnding::class)->assertOk();
        Livewire::test(SignupsChart::class)->assertOk();
    }
}
