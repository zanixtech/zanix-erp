<?php

namespace Tests\Feature\Printing;

use App\Attachments\AttachmentService;
use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Metadata\DocumentService;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Printing\PrintContext;
use App\Printing\PrintRenderer;
use App\Selling\SellingChain;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class ItemImagesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private Document $fan;

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->documents = app(DocumentService::class);
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->value('id')], $this->admin)->id;
    }

    public function test_an_attached_image_becomes_the_item_image_and_prints_small_when_asked(): void
    {
        $service = app(AttachmentService::class);
        $photo = $service->store($this->fan, UploadedFile::fake()->image('fan.png', 1200, 800), $this->admin);
        $service->setItemImage($photo, $this->admin);
        $this->assertSame(Attachment::ITEM_IMAGE, $photo->refresh()->role);

        $other = $service->store($this->fan, UploadedFile::fake()->image('fan-2.jpg', 300, 300), $this->admin);
        $service->setItemImage($other, $this->admin);
        $this->assertSame([null, Attachment::ITEM_IMAGE], [$photo->refresh()->role, $other->refresh()->role], 'One image per item');
        $service->setItemImage($photo, $this->admin);

        $invoice = $this->invoice(['print_item_images' => true]);
        $rows = app(PrintContext::class)->build($invoice, 'en')['doc']['items'];
        $this->assertStringStartsWith('data:image/jpeg;base64,', $rows[0]['image']);
        $this->assertSame([AttachmentService::THUMBNAIL, AttachmentService::THUMBNAIL], array_slice(getimagesizefromstring(base64_decode(substr($rows[0]['image'], 23))), 0, 2), 'A small square copy, so every line prints it the same size');
        $this->assertTrue(Storage::disk('local')->exists($photo->path.'.thumb.jpg'), 'Made once and kept');

        $html = app(PrintRenderer::class)->html($invoice, null, 'en');
        $this->assertStringContainsString('class="zx-item-image"><img src="data:image/jpeg;base64,', $html);
        $this->assertStringNotContainsString('Show Item Images When Printed', $html, 'The setting itself is not printed');

        $plain = $this->invoice();
        $this->assertArrayNotHasKey('image', app(PrintContext::class)->build($plain, 'en')['doc']['items'][0]);
        $this->assertStringNotContainsString('zx-item-image"><img', app(PrintRenderer::class)->html($plain, null, 'en'));

        $service->delete($photo, $this->admin);
        $this->assertFalse(Storage::disk('local')->exists($photo->path.'.thumb.jpg'), 'The small copy goes with the image');
        $this->assertNull(app(PrintContext::class)->build($invoice, 'en')['doc']['items'][0]['image'], 'An item without an image prints without one');
    }

    public function test_only_images_on_items_can_be_item_images(): void
    {
        $service = app(AttachmentService::class);
        $pdf = $service->store($this->fan, UploadedFile::fake()->create('manual.pdf', 10, 'application/pdf'), $this->admin);
        $onCompany = $service->store(Document::for(DocType::named('company'))->newQuery()->findOrFail(Company::query()->value('id')), UploadedFile::fake()->image('shop.png'), $this->admin);

        foreach ([$pdf, $onCompany] as $attachment) {
            try {
                $service->setItemImage($attachment, $this->admin);
                $this->fail('Refused');
            } catch (ValidationException $e) {
                $this->assertSame('Only a PNG, JPG or WEBP image attached to an item can be its image.', $e->errors()['file'][0]);
            }
        }
    }

    public function test_the_choice_follows_the_order_to_its_invoice(): void
    {
        $order = $this->documents->submit($this->documents->create(DocType::named('sales_order'), ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(),
            'print_item_images' => true, 'items' => [['item_id' => $this->fan->id, 'qty' => '1', 'rate' => '60000']]], $this->admin), $this->admin);

        $invoice = app(SellingChain::class)->make($order, 'sales_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'), ['update_stock' => false]);

        $this->assertTrue((bool) $invoice->refresh()->print_item_images);
    }

    public function test_the_image_header_uploads_and_removes_the_item_image_at_the_top(): void
    {
        Livewire::test(EditDocument::class, ['doctype' => 'item', 'id' => $this->fan->id])
            ->assertSee('Add item image')
            ->callAction('uploadImage', ['file' => UploadedFile::fake()->image('fan.png', 800, 600)])
            ->assertNotified('Item image set.');
        $this->assertSame(Attachment::ITEM_IMAGE, Attachment::query()->where(['document_id' => $this->fan->id, 'role' => Attachment::ITEM_IMAGE])->sole()->role);

        Livewire::test(EditDocument::class, ['doctype' => 'item', 'id' => $this->fan->id])
            ->call('removeImage')->assertNotified('Item image removed.');
        $this->assertSame(0, Attachment::query()->where(['document_id' => $this->fan->id, 'role' => Attachment::ITEM_IMAGE])->count());
    }

    public function test_the_image_can_be_picked_while_creating_the_item_and_is_attached_on_save(): void
    {
        Livewire::test(CreateDocument::class, ['doctype' => 'item'])
            ->assertSee('Add item image')
            ->callAction('uploadImage', ['file' => UploadedFile::fake()->image('new.png', 400, 400)])
            ->assertSee('new.png')->assertSee('saved when you click Save')
            ->fillForm(['name' => 'NEW-ITEM', 'item_name' => 'New item',
                'item_group_id' => DB::table('item_groups')->value('id'),
                'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
                'is_stock_item' => false])
            ->call('create');
        $newId = Document::for(DocType::named('item'))->newQuery()->where('name', 'NEW-ITEM')->sole()->id;
        $image = Attachment::query()->where(['document_id' => $newId, 'role' => Attachment::ITEM_IMAGE])->sole();
        $this->assertSame('new.png', $image->file_name);
    }

    public function test_the_print_dialog_lets_the_user_tick_images_for_this_print_and_remembers_it(): void
    {
        $service = app(AttachmentService::class);
        Storage::fake('local');
        $photo = $service->store($this->fan, UploadedFile::fake()->image('fan.png', 400, 300), $this->admin);
        $service->setItemImage($photo, $this->admin);
        $invoice = $this->invoice(); // print_item_images is OFF

        // Without the ?images= override, nothing shows.
        $this->assertStringNotContainsString('zx-item-image"><img', $this->get('http://acme.zanix.test/print/sales_invoice/'.$invoice->id)->getContent());
        // The dialog's tick box turns them on for this print...
        $html = $this->get('http://acme.zanix.test/print/sales_invoice/'.$invoice->id.'?images=1')->getContent();
        $this->assertStringContainsString('zx-item-image"><img src="data:image/jpeg;base64,', $html);
        // ...and the Livewire action remembers the choice on the document.
        Livewire::test(EditDocument::class, ['doctype' => 'sales_invoice', 'id' => $invoice->id])
            ->callAction('print', ['format' => 'standard', 'language' => 'en', 'images' => true]);
        $this->assertTrue((bool) $invoice->refresh()->print_item_images, 'Ticking remembers the choice');
        // Unticking clears it.
        Livewire::test(EditDocument::class, ['doctype' => 'sales_invoice', 'id' => $invoice->id])
            ->callAction('print', ['format' => 'standard', 'language' => 'en', 'images' => false]);
        $this->assertFalse((bool) $invoice->refresh()->print_item_images);
    }

    private function invoice(array $extra = []): Document
    {
        return $this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan->id, 'qty' => '1', 'rate' => '60000']]], $this->admin);
    }
}
