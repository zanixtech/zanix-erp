<?php

namespace Tests\Feature\Attachments;

use App\Attachments\AttachmentService;
use App\Audit\AuditTrail;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\App\Pages\StoragePage;
use App\Models\Attachment;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\PermissionDenied;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Printing\PrintRenderer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class AttachmentTest extends MetadataTestCase
{
    private Document $companyDoc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('tmp-for-tests'); // Livewire's temporary upload disk in tests
        $this->companyDoc = Document::for(DocType::named('company'))->newQuery()->findOrFail($this->company->id);
    }

    public function test_files_are_stored_privately_and_logged(): void
    {
        $file = app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('contract.pdf', 120, 'application/pdf'), $this->admin);

        Storage::disk('local')->assertExists($file->path);
        $this->assertSame('contract.pdf', $file->file_name);
        $this->assertSame(120 * 1024, $file->size);
        $this->assertStringStartsWith('attachments/company/', $file->path);
        $this->assertSame(['file' => 'contract.pdf'], app(AuditTrail::class)->for($this->companyDoc)->first()->details);
    }

    public function test_dangerous_or_huge_files_are_refused_with_a_reason(): void
    {
        $service = app(AttachmentService::class);

        $this->assertRefused(fn () => $service->store($this->companyDoc, UploadedFile::fake()->create('page.html', 1, 'text/html'), $this->admin),
            '"page.html" is a kind of file Zanix doesn\'t accept.');
        $this->assertRefused(fn () => $service->store($this->companyDoc, UploadedFile::fake()->create('logo.svg', 1, 'image/svg+xml'), $this->admin),
            '"logo.svg" is a kind of file Zanix doesn\'t accept.');
        $this->assertRefused(fn () => $service->store($this->companyDoc, UploadedFile::fake()->create('scan.pdf', 26 * 1024, 'application/pdf'), $this->admin),
            '"scan.pdf" is 26 MB; files can be at most 25 MB.');
    }

    public function test_the_company_storage_limit_is_enforced(): void
    {
        $this->tenant->update(['storage_limit_mb' => 1]);
        $service = app(AttachmentService::class);
        $service->store($this->companyDoc, UploadedFile::fake()->create('a.pdf', 700, 'application/pdf'), $this->admin);

        $this->assertRefused(fn () => $service->store($this->companyDoc, UploadedFile::fake()->create('b.pdf', 400, 'application/pdf'), $this->admin),
            'Not enough storage for "b.pdf" (400 KB): this company uses 700 KB of 1 MB.');
    }

    public function test_attaching_needs_change_permission_and_downloading_needs_read(): void
    {
        $file = app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), $this->admin);
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);

        try {
            app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('b.pdf', 10, 'application/pdf'), $clerk);
            $this->fail('Expected a permission error.');
        } catch (PermissionDenied) {
        }

        $this->get("http://acme.zanix.test/attachments/{$file->id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->flushSession();
        $this->actingAs($clerk)->get("http://acme.zanix.test/attachments/{$file->id}")->assertForbidden();

        $role = app(RoleManager::class)->create('Viewer');
        app(RoleManager::class)->setPermissions($role, [DocType::named('company')->id => ['read']]);
        app(UserManager::class)->setRoles($clerk, [$role->id]);
        $this->get("http://acme.zanix.test/attachments/{$file->id}")->assertOk();
    }

    public function test_only_images_and_pdfs_open_in_the_browser(): void
    {
        $pdf = app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), $this->admin);
        $sheet = app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('b.csv', 1, 'text/csv'), $this->admin);

        $this->assertStringStartsWith('inline', $this->get("http://acme.zanix.test/attachments/{$pdf->id}")->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment', $this->get("http://acme.zanix.test/attachments/{$sheet->id}")->headers->get('Content-Disposition'));
    }

    public function test_removing_a_file_deletes_it_and_logs_it(): void
    {
        $file = app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), $this->admin);

        app(AttachmentService::class)->delete($file, $this->admin);

        Storage::disk('local')->assertMissing($file->path);
        $this->assertSame('attachment_removed', app(AuditTrail::class)->for($this->companyDoc)->first()->action);
    }

    public function test_a_company_logo_prints_on_its_documents(): void
    {
        $logo = app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->image('logo.png', 200, 80), $this->admin);
        app(AttachmentService::class)->setLogo($logo, $this->admin);

        $html = app(PrintRenderer::class)->html($this->companyDoc->fresh(), null, 'en');
        $this->assertStringContainsString('<img src="data:image/png;base64,', $html);

        $pdf = app(PrintRenderer::class)->pdf($this->companyDoc->fresh(), null, 'en');
        $this->assertStringContainsString('/Subtype /Image', $pdf, 'The logo is embedded in the PDF');
    }

    public function test_the_document_page_lists_and_attaches_files(): void
    {
        app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('existing.pdf', 10, 'application/pdf'), $this->admin);

        Livewire::test(EditDocument::class, ['doctype' => 'company', 'id' => $this->company->id])
            ->assertSee('Attachments')
            ->assertSee('existing.pdf')
            ->callAction('attach', ['files' => [UploadedFile::fake()->create('new.xlsx', 5)]])
            ->assertHasNoActionErrors()
            ->assertSee('new.xlsx');

        $this->assertSame(2, Attachment::query()->count());
    }

    public function test_livewire_file_uploads_work_on_a_tenant_subdomain(): void
    {
        // Regression: the upload endpoint looked the signed-in user up in the central database.
        $path = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), absolute: false);

        $this->post('http://acme.zanix.test'.$path, ['files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]])
            ->assertOk()
            ->assertJsonStructure(['paths']);
    }

    public function test_the_storage_page_shows_usage_and_largest_files(): void
    {
        app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('big.pdf', 2048, 'application/pdf'), $this->admin);
        app(AttachmentService::class)->store($this->companyDoc, UploadedFile::fake()->create('small.pdf', 1, 'application/pdf'), $this->admin);

        Livewire::test(StoragePage::class)
            ->assertSee('2 MB of 1 GB used')
            ->assertCanSeeTableRecords(Attachment::query()->orderByDesc('size')->get(), inOrder: true);
    }

    private function assertRefused(callable $call, string $startsWith): void
    {
        try {
            $call();
            $this->fail("Expected: {$startsWith}");
        } catch (ValidationException $e) {
            $this->assertStringStartsWith($startsWith, $e->errors()['file'][0]);
        }
    }
}
