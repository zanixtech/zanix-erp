<?php

namespace Tests\Feature\Owner;

use App\Enums\TenantStatus;
use App\Jobs\ExportTenantData;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;
use ZipArchive;

class DashboardExportTest extends MetadataTestCase
{
    public function test_a_full_export_has_every_record_the_users_without_secrets_and_the_files_even_when_read_only(): void
    {
        Storage::fake('local');
        app(DocumentService::class)->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'جاف هۆم',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin);
        Storage::disk('local')->put('attachments/contract.pdf', '%PDF-1.4 test');
        DB::table('attachments')->insert(['doc_type_id' => DocType::named('company')->id, 'document_id' => $this->company->id, 'path' => 'attachments/contract.pdf',
            'file_name' => 'contract.pdf', 'mime_type' => 'application/pdf', 'size' => 13, 'created_at' => now(), 'updated_at' => now()]);
        $this->tenant->forceFill(['status' => TenantStatus::Cancelled, 'delete_after' => now()->addDays(30)])->save(); // they can still export

        (new ExportTenantData($this->tenant->id, $this->admin->id))->handle();

        $exports = [];
        $this->withoutVite()->get('http://acme.zanix.test/next/settings/export')->assertOk()->assertInertia(function (Assert $page) use (&$exports) {
            $exports = $page->toArray()['props']['exports'];
        });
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
}
