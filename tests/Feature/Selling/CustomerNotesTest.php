<?php

namespace Tests\Feature\Selling;

use App\Attachments\AttachmentService;
use App\Audit\AuditTrail;
use App\Exports\DataExport;
use App\Metadata\DocumentService;
use App\Models\Attachment;
use App\Models\CustomerNote;
use App\Models\CustomerPrivateDetail;
use App\Models\DocType;
use App\Models\Document;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\SecurityLog;
use App\Permissions\UserManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Metadata\MetadataTestCase;
use ZipArchive;

/** The Notes tab of a customer's page: notes with files, and private details (Aga, 2027-01-01). */
class CustomerNotesTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    private Document $customer;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->customer = $this->newCustomer('C-JAFF', 'Jaff Home');
        $this->url = self::APP.'/next/d/customer/'.$this->customer->id;
    }

    public function test_a_note_with_files_is_written_pinned_changed_and_deleted(): void
    {
        $this->postJson($this->url.'/notes', ['body' => 'Prefers delivery on Sunday', 'files' => [UploadedFile::fake()->image('shop.jpg'), UploadedFile::fake()->create('contract.pdf', 20, 'application/pdf')]])->assertOk();
        $this->postJson($this->url.'/notes', ['body' => 'Newer'])->assertOk();
        $first = CustomerNote::query()->orderBy('id')->firstOrFail();

        $this->assertSame(['Newer', 'Prefers delivery on Sunday'], array_column($this->notes()['items'], 'body'));
        $this->postJson("{$this->url}/notes/{$first->id}/pin", ['pinned' => 1])->assertOk();
        $listed = $this->notes()['items'][0];
        $this->assertSame(['Prefers delivery on Sunday', true, $this->admin->name, ['shop.jpg', 'contract.pdf']], [$listed['body'], $listed['pinned'], $listed['by'], array_column($listed['files'], 'name')]);
        $this->get(self::APP.'/attachments/'.$listed['files'][0]['id'])->assertOk();
        $this->assertSame([], $this->extras()['attachments']['files'], 'A note\'s files are on the note, not repeated under the form');

        $this->postJson("{$this->url}/notes/{$first->id}", ['body' => 'Prefers Monday', 'remove' => [$listed['files'][0]['id']]])->assertOk();
        $listed = $this->notes()['items'][0];
        $this->assertSame(['Prefers Monday', ['contract.pdf']], [$listed['body'], array_column($listed['files'], 'name')]);
        $this->assertNotNull($listed['edited']);
        $this->assertCount(1, Storage::disk('local')->allFiles('attachments'));

        $this->deleteJson("{$this->url}/notes/{$first->id}")->assertOk();
        $this->assertSame(['Newer'], array_column($this->notes()['items'], 'body'));
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    public function test_an_empty_note_or_a_refused_file_saves_nothing(): void
    {
        $this->postJson($this->url.'/notes', ['body' => '  '])->assertJsonValidationErrors(['body' => 'Write something or add a file.']);
        $this->postJson($this->url.'/notes', ['body' => 'Hello', 'files' => [UploadedFile::fake()->create('ok.pdf', 5, 'application/pdf'), UploadedFile::fake()->create('page.html', 1, 'text/html')]])
            ->assertJsonValidationErrors('file');

        $this->assertSame([0, 0], [CustomerNote::query()->count(), Attachment::query()->count()]);
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'), 'The accepted file is taken back too');
    }

    public function test_who_may_read_and_change_notes(): void
    {
        $this->postJson($this->url.'/notes', ['body' => 'By the admin'])->assertOk();
        $note = CustomerNote::query()->firstOrFail();
        $elsewhere = self::APP.'/next/d/customer/'.$this->newCustomer('C-TWO', 'Second')->id;
        $this->deleteJson("{$elsewhere}/notes/{$note->id}")->assertNotFound();

        $this->signInAs('reader@acme.test', ['read']);
        $this->assertSame([false, false], [$this->notes()['canAdd'], $this->notes()['items'][0]['canChange']]);
        $this->postJson($this->url.'/notes', ['body' => 'No'])->assertForbidden();
        $this->postJson("{$this->url}/notes/{$note->id}/pin", ['pinned' => 1])->assertForbidden();

        $this->signInAs('writer@acme.test', ['read', 'write']);
        $this->postJson($this->url.'/notes', ['body' => 'Mine'])->assertOk();
        $this->postJson("{$this->url}/notes/{$note->id}", ['body' => 'Changed'])->assertForbidden();
        $this->deleteJson("{$this->url}/notes/{$note->id}")->assertForbidden();
        $this->assertSame(['Mine' => true, 'By the admin' => false], array_column($this->notes()['items'], 'canChange', 'body'));

        $this->signInAs('stranger@acme.test', []);
        $this->postJson($this->url.'/notes', ['body' => 'No'])->assertForbidden();
    }

    public function test_private_details_are_encrypted_and_only_sent_when_asked_for(): void
    {
        $secret = " p٣ss 'Word'  ";
        $detail = $this->savePrivate(['secret_as_typed' => $secret, 'details' => 'Recovery 998877', 'url' => 'mail.example.com', 'files' => [UploadedFile::fake()->createWithContent('service.json', '{"key":"TOP-SECRET"}')]]);

        $this->assertSame($secret, $detail->secret, 'Kept exactly as typed: digits and spaces too');
        $row = (array) DB::table('customer_private_details')->first();
        foreach (['username' => 'owner@jaff.test', 'secret' => 'Word', 'details' => '998877'] as $column => $plain) {
            $this->assertNotEmpty($row[$column]);
            $this->assertStringNotContainsString($plain, $row[$column]);
        }
        $file = Attachment::query()->firstOrFail();
        $this->assertStringNotContainsString('TOP-SECRET', Storage::disk('local')->get($file->path));

        $page = $this->get($this->url)->assertOk();
        $listed = $page->inertiaProps()['extras']['notes']['private']['items'][0];
        $this->assertSame(['Company Gmail', 'owner@jaff.test', 'https://mail.example.com', true, true], [$listed['title'], $listed['username'], $listed['url'], $listed['hasSecret'], $listed['hasDetails']]);
        $this->assertStringNotContainsString('998877', $page->getContent());
        $this->assertStringNotContainsString('Word', json_encode($listed));

        $answer = $this->postJson("{$this->url}/private/{$detail->id}/reveal")->assertOk()->assertExactJson(['secret' => $secret, 'details' => 'Recovery 998877']);
        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $download = $this->get(self::APP.'/attachments/'.$file->id)->assertOk();
        $this->assertSame('{"key":"TOP-SECRET"}', $download->getContent());
        $this->assertStringStartsWith('attachment', $download->headers->get('Content-Disposition'));

        $events = SecurityEvent::query()->whereIn('event', [SecurityLog::PRIVATE_ADDED, SecurityLog::PRIVATE_VIEWED])->orderBy('id')->get();
        $this->assertSame([SecurityLog::PRIVATE_ADDED, SecurityLog::PRIVATE_VIEWED, SecurityLog::PRIVATE_VIEWED], $events->pluck('event')->all());
        $this->assertSame(['customer' => 'Jaff Home', 'title' => 'Company Gmail'], collect($events[1]->details)->sortKeys()->all());
        $this->assertStringNotContainsString('service.json', app(AuditTrail::class)->for($this->customer)->toJson(), 'The activity everyone reads doesn\'t name private files');
    }

    public function test_private_details_are_changed_and_deleted_with_their_files(): void
    {
        $detail = $this->savePrivate(['files' => [UploadedFile::fake()->create('a.pem', 1), UploadedFile::fake()->create('b.pdf', 1, 'application/pdf')]]);
        $this->postJson("{$this->url}/private/{$detail->id}", ['kind' => 'api', 'title' => 'Maps', 'secret_as_typed' => 'AIza', 'remove' => [$detail->files[0]->id]])->assertOk();
        $detail = $detail->fresh();
        $this->assertSame(['api', 'Maps', null, 'AIza', ['b.pdf']], [$detail->kind, $detail->title, $detail->username, $detail->secret, $detail->files->pluck('file_name')->all()]);

        $this->deleteJson("{$this->url}/private/{$detail->id}")->assertOk();
        $this->assertSame([0, 0, []], [CustomerPrivateDetail::query()->count(), Attachment::query()->count(), Storage::disk('local')->allFiles('attachments')]);
        $this->assertSame(1, SecurityEvent::query()->where('event', SecurityLog::PRIVATE_DELETED)->count());
    }

    public function test_mistakes_are_named_and_unsafe_links_refused(): void
    {
        $this->postJson($this->url.'/private', ['kind' => 'email', 'title' => ''])->assertJsonValidationErrors('title');
        foreach (['javascript://x.com/%0aalert(1)', 'ftp://example.com', 'not an address'] as $url) {
            $this->postJson($this->url.'/private', ['kind' => 'email', 'title' => 'X', 'url' => $url])->assertJsonValidationErrors(['url' => 'That isn\'t a web address.']);
        }
        $this->postJson($this->url.'/notes', ['body' => 'Key', 'files' => [UploadedFile::fake()->create('a.pem', 1)]])->assertJsonValidationErrors('file');
        $this->postJson($this->url.'/private', ['kind' => 'email', 'title' => 'X', 'files' => [UploadedFile::fake()->create('big.pdf', 11 * 1024, 'application/pdf')]])
            ->assertJsonValidationErrors(['file' => 'files can be at most 10 MB']);
        $this->assertSame(0, CustomerPrivateDetail::query()->count());
    }

    public function test_only_administrators_and_allowed_roles_know_about_private_details(): void
    {
        $detail = $this->savePrivate(['files' => [UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')]]);
        $file = self::APP.'/attachments/'.$detail->files[0]->id;

        $clerk = $this->signInAs('clerk@acme.test', ['read', 'write', 'delete']);
        $this->assertNull($this->notes()['private']);
        $this->assertStringNotContainsString('owner@jaff.test', $this->get($this->url)->getContent());
        $this->postJson("{$this->url}/private/{$detail->id}/reveal")->assertNotFound();
        $this->postJson($this->url.'/private', ['kind' => 'email', 'title' => 'X'])->assertNotFound();
        $this->deleteJson("{$this->url}/private/{$detail->id}")->assertNotFound();
        $this->get($file)->assertNotFound();
        $this->delete("{$this->url}/attachments/{$detail->files[0]->id}")->assertNotFound();

        $role = $clerk->roles()->firstOrFail();
        app(RoleManager::class)->setSeesPrivate($role, true);
        $this->assertCount(1, $this->notes()['private']['items']);
        $this->postJson("{$this->url}/private/{$detail->id}/reveal")->assertOk();
        $this->get($file)->assertOk();
        $this->assertSame(true, SecurityEvent::query()->where('event', SecurityLog::ROLE_PERMISSIONS_CHANGED)->latest('id')->first()->details['can_see_private']);

        // The right is about customers they can open, nothing more.
        app(RoleManager::class)->setPermissions($role, []);
        $this->postJson("{$this->url}/private/{$detail->id}/reveal")->assertForbidden();
        $this->get($file)->assertForbidden();
    }

    public function test_the_roles_screen_turns_the_right_on_and_off(): void
    {
        $this->post(self::APP.'/next/settings/roles', ['name' => 'Support', 'can_see_private' => true])->assertSessionHasNoErrors();
        $role = DB::table('roles')->where('name', 'Support')->first();
        $this->assertTrue((bool) $role->can_see_private);
        $this->put(self::APP."/next/settings/roles/{$role->id}", ['name' => 'Support'])->assertSessionHasNoErrors();
        $this->assertFalse((bool) DB::table('roles')->where('id', $role->id)->value('can_see_private'));
    }

    public function test_the_api_and_the_export_leave_private_details_out(): void
    {
        $this->postJson($this->url.'/notes', ['body' => 'A note to export', 'files' => [UploadedFile::fake()->create('note.pdf', 1, 'application/pdf')]])->assertOk();
        $this->savePrivate(['files' => [UploadedFile::fake()->create('private.pdf', 1, 'application/pdf')]]);
        $this->assertSame([], app(AttachmentService::class)->for($this->customer)->all(), 'What the API lists');

        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path(app(DataExport::class)->make()));
        $names = implode("\n", array_map(fn ($i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1)));
        $this->assertStringContainsString('A note to export', $zip->getFromName('records/customer_notes.csv'));
        $this->assertStringContainsString('note.pdf', $names);
        $this->assertStringNotContainsString('private', $names);
        $this->assertStringContainsString('private details', $zip->getFromName('README.txt'));
    }

    public function test_deleting_the_customer_takes_everything_along(): void
    {
        $this->postJson($this->url.'/notes', ['body' => 'x', 'files' => [UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')]])->assertOk();
        $this->savePrivate(['files' => [UploadedFile::fake()->create('b.pdf', 1, 'application/pdf')]]);

        app(DocumentService::class)->delete($this->customer, $this->admin);

        $this->assertSame([0, 0, 0, []], [CustomerNote::query()->count(), CustomerPrivateDetail::query()->count(), Attachment::query()->count(), Storage::disk('local')->allFiles('attachments')]);
    }

    private function newCustomer(string $id, string $name): Document
    {
        return app(DocumentService::class)->create(DocType::named('customer'), ['name' => $id, 'phone' => self::uniquePhone(), 'customer_name' => $name,
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin);
    }

    private function savePrivate(array $data = []): CustomerPrivateDetail
    {
        $this->postJson($this->url.'/private', $data + ['kind' => 'email', 'title' => 'Company Gmail', 'username' => 'owner@jaff.test', 'secret_as_typed' => 'secret-1'])->assertOk();

        return CustomerPrivateDetail::query()->with('files')->latest('id')->firstOrFail();
    }

    /** @param list<string> $customers what their role may do with customers */
    private function signInAs(string $email, array $customers): User
    {
        $role = app(RoleManager::class)->create($email);
        app(RoleManager::class)->setPermissions($role, [DocType::named('customer')->id => $customers]);
        $user = app(UserManager::class)->create(['name' => $email, 'email' => $email, 'password' => 'secret-secret-1']);
        app(UserManager::class)->setRoles($user, [$role->id]);
        $this->flushSession();
        $this->actingAs($user);

        return $user;
    }

    private function extras(): array
    {
        return $this->get($this->url)->assertOk()->inertiaProps()['extras'];
    }

    private function notes(): array
    {
        return $this->extras()['notes'];
    }
}
