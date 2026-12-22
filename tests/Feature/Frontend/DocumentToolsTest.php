<?php

namespace Tests\Feature\Frontend;

use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\Jobs\SendDocumentEmail;
use App\Messaging\EmailSettings;
use App\Metadata\DataTranslations;
use App\Metadata\DefaultScope;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Metadata\UserFormPreferences;
use App\Models\Attachment;
use App\Models\DocType;
use App\Models\Document;
use App\Notices\NoticeDisplay;
use App\Permissions\UserManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** What surrounds a document on the React screens: picture, attachments, activity, print, send, My form, languages. */
class DocumentToolsTest extends MetadataTestCase
{
    private const ITEMS = 'http://acme.zanix.test/next/d/item';

    private Document $fan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->fan = app(DocumentService::class)->create(DocType::named('item'), $this->item('FAN', 'Ceiling fan'), $this->admin);
    }

    public function test_a_new_items_picture_waits_for_save_and_is_attached_with_it(): void
    {
        $this->get(self::ITEMS.'/new')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('extras.image.add', 'Add item image')
            ->where('extras.image.pending', 'saved when you click Save')
            ->missing('extras.attachments')
            ->etc());

        $r = $this->post(self::ITEMS, ['values' => $this->item('NEW-ITEM', 'New item'), 'image' => UploadedFile::fake()->image('new.png', 400, 400)]);
        $r->assertSessionHasNoErrors();

        $item = Document::for(DocType::named('item'))->newQuery()->where('name', 'NEW-ITEM')->sole();
        $this->assertSame('new.png', Attachment::query()->where(['document_id' => $item->id, 'role' => Attachment::ITEM_IMAGE])->sole()->file_name);
    }

    public function test_files_are_attached_used_as_the_picture_and_removed(): void
    {
        $url = self::ITEMS.'/'.$this->fan->id;

        $this->from($url)->post($url.'/attachments', ['files' => [
            UploadedFile::fake()->create('manual.pdf', 20, 'application/pdf'),
            UploadedFile::fake()->image('fan.png'),
            UploadedFile::fake()->create('page.html', 1, 'text/html'),
        ]])->assertRedirect($url);
        [$refused, $attached] = $this->notices();
        $this->assertStringStartsWith('"page.html" is a kind of file Zanix doesn\'t accept.', $refused);
        $this->assertSame('2 files attached.', $attached);

        $photo = Attachment::query()->where('file_name', 'fan.png')->sole();
        $props = $this->props($url);
        $this->assertSame(['manual.pdf', 'fan.png'], collect($props['extras']['attachments']['files'])->pluck('name')->sort()->values()->reverse()->values()->all());
        $this->assertSame('Use as item image', collect($props['extras']['attachments']['files'])->firstWhere('name', 'fan.png')['use']);
        $this->assertNull(collect($props['extras']['attachments']['files'])->firstWhere('name', 'manual.pdf')['use'], 'Only images can be the picture');
        $this->assertNotEmpty($props['extras']['activity']['items'], 'Attaching is in the activity');

        $this->post($url.'/attachments/'.$photo->id.'/use')->assertRedirect();
        $this->assertSame(Attachment::ITEM_IMAGE, $photo->fresh()->role);
        $this->assertNotNull($this->props($url)['extras']['image']['url']);

        $this->delete($url.'/image')->assertRedirect();
        $this->assertNull($photo->fresh());
        $this->delete($url.'/image')->assertNotFound();

        $manual = Attachment::query()->where('file_name', 'manual.pdf')->sole();
        $this->delete($url.'/attachments/'.$manual->id)->assertRedirect();
        $this->assertNull($manual->fresh());
    }

    public function test_the_picture_is_uploaded_straight_onto_a_saved_item(): void
    {
        $url = self::ITEMS.'/'.$this->fan->id;
        $this->post($url.'/image', ['image' => UploadedFile::fake()->image('fan.jpg')])->assertRedirect();

        $this->assertSame('fan.jpg', Attachment::query()->where(['document_id' => $this->fan->id, 'role' => Attachment::ITEM_IMAGE])->sole()->file_name);
        $this->post('http://acme.zanix.test/next/d/company/'.$this->company->id.'/image', ['image' => UploadedFile::fake()->image('logo.png')])->assertRedirect();
        $this->assertSame('logo.png', Attachment::query()->where('role', Attachment::LOGO)->sole()->file_name);
    }

    public function test_print_and_send_are_filled_in_for_the_document(): void
    {
        $extras = $this->props('http://acme.zanix.test/next/d/company/'.$this->company->id)['extras'];

        $this->assertSame(route('zanix.print', ['doctype' => 'company', 'id' => $this->company->id]), $extras['print']['url']);
        $this->assertSame('standard', $extras['print']['format']);
        $this->assertNull($extras['print']['images'], 'Companies have no item images to print');
        $this->assertSame('Company Acme Trading from Acme Trading', $extras['send']['email']['subject']);
        $this->assertNull($extras['summary']);
    }

    public function test_show_item_images_is_remembered_on_the_document_and_trade_documents_get_a_summary(): void
    {
        $customer = app(DocumentService::class)->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->value('id')], $this->admin);
        $invoice = app(DocumentService::class)->create(DocType::named('sales_invoice'), ['customer_id' => $customer->id, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan->id, 'qty' => '1', 'rate' => '60000']]], $this->admin);
        $url = 'http://acme.zanix.test/next/d/sales_invoice/'.$invoice->id;

        $extras = $this->props($url)['extras'];
        $this->assertFalse($extras['print']['images']);
        $this->assertNotEmpty($extras['summary']['amounts']);

        $this->postJson($url.'/print-images', ['images' => true])->assertOk();
        $this->assertTrue((bool) $invoice->refresh()->print_item_images);
        $this->postJson($url.'/print-images', ['images' => false])->assertOk();
        $this->assertFalse((bool) $invoice->refresh()->print_item_images);
        $this->postJson(self::ITEMS.'/'.$this->fan->id.'/print-images', ['images' => true])->assertNotFound();
    }

    public function test_email_needs_a_set_up_account_and_valid_addresses(): void
    {
        Queue::fake();
        $url = 'http://acme.zanix.test/next/d/company/'.$this->company->id;
        $send = ['to' => ['jaff@example.com'], 'subject' => 'S', 'message' => 'M', 'format' => 'standard', 'language' => 'en'];

        $this->from($url)->post($url.'/email', ['to' => ['not-an-address']] + $send)
            ->assertSessionHasErrors(['to.0' => '"not-an-address" is not an email address. Check it and try again.']);

        $this->from($url)->post($url.'/email', $send)->assertRedirect($url);
        $this->assertSame(['Email isn\'t set up for this company, so nothing was sent. An administrator can set it up under Settings → Email.'], $this->notices());
        Queue::assertNothingPushed();

        config(['zanix.platform_email' => true]);
        (new EmailSettings(mode: EmailSettings::PLATFORM))->save();
        $this->post($url.'/email', $send)->assertRedirect();
        Queue::assertPushed(SendDocumentEmail::class, fn ($job) => $job->to === ['jaff@example.com'] && $job->userId === $this->admin->id);
    }

    public function test_whatsapp_gets_the_pdf_and_is_recorded(): void
    {
        $url = 'http://acme.zanix.test/next/d/company/'.$this->company->id;

        $this->postJson($url.'/whatsapp', ['phone' => '+964 ٧٥٠ 123 4567', 'message' => 'Hello', 'language' => 'ckb'])->assertOk()->assertJson([
            'pdfUrl' => route('zanix.print', ['doctype' => 'company', 'id' => $this->company->id, 'pdf' => 1, 'lang' => 'ckb']),
            'phone' => '9647501234567',
            'message' => 'Hello',
        ]);
        $this->postJson($url.'/whatsapp', ['phone' => '---', 'message' => 'Hello', 'language' => 'en'])->assertJsonValidationErrors('phone');

        $company = Document::for(DocType::named('company'))->newQuery()->findOrFail($this->company->id);
        $this->assertSame(Activity::SentWhatsApp->value, app(AuditTrail::class)->for($company)->first()->action);
    }

    public function test_my_form_hides_fields_and_keeps_my_defaults(): void
    {
        $myForm = $this->props(self::ITEMS.'/new')['extras']['myForm'];
        $hide = $myForm['hideable'][0]['value'];

        $this->post(self::ITEMS.'/my-form', ['hidden' => [$hide], 'defaults' => ['description' => 'From the main store']])->assertRedirect();

        $item = DocType::named('item');
        $this->assertSame([$hide], app(UserFormPreferences::class)->hiddenFields($this->admin, $item));
        $this->assertSame('From the main store', app(FieldDefaults::class)->at($item, DefaultScope::User, $this->admin->id)['description'] ?? null);
        $this->assertNotContains($hide, collect($this->props(self::ITEMS.'/new')['layout'])->pluck('sections')->flatten(1)->pluck('columns')->flatten(2)->pluck('name')->all());
    }

    public function test_values_in_other_languages_are_saved_with_the_record(): void
    {
        $url = 'http://acme.zanix.test/next/d/uom';
        $this->assertSame(['en', 'ckb', 'ar'], array_column($this->props($url.'/new')['extras']['languages'], 'code'));

        $this->post($url, ['values' => ['uom_name' => 'Crate', '_translations' => ['uom_name' => ['ckb' => 'سندوق']]]])->assertSessionHasNoErrors();
        $crate = Document::for(DocType::named('uom'))->newQuery()->where('uom_name', 'Crate')->sole();
        $this->assertSame(['uom_name' => ['ckb' => 'سندوق']], app(DataTranslations::class)->for(DocType::named('uom'), $crate->id));

        $this->put($url.'/'.$crate->id, ['values' => ['uom_name' => 'Crate', '_translations' => ['uom_name' => ['ckb' => '', 'ar' => 'صندوق']]]])->assertSessionHasNoErrors();
        $this->assertSame(['ar' => 'صندوق'], $this->props($url.'/'.$crate->id)['values']['_translations']['uom_name']);
    }

    public function test_attaching_needs_permission_to_change_the_record(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->post(self::ITEMS.'/'.$this->fan->id.'/attachments', ['files' => [UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')]])->assertForbidden();
        $this->post(self::ITEMS.'/my-form', ['hidden' => []])->assertForbidden();
        $this->assertSame(0, Attachment::query()->count());
    }

    /** @return array<string, mixed> */
    private function item(string $code, string $name): array
    {
        return ['name' => $code, 'item_name' => $name, 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')];
    }

    /** @return list<string> */
    private function notices(): array
    {
        return array_column(session(NoticeDisplay::SESSION_KEY, []), 'title');
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
