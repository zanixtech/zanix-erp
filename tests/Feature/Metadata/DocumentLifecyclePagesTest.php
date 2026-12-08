<?php

namespace Tests\Feature\Metadata;

use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use App\Notices\NoticeDisplay;
use Inertia\Testing\AssertableInertia as Assert;

class DocumentLifecyclePagesTest extends MetadataTestCase
{
    private const BASE = 'http://acme.zanix.test/next/d/test_order';

    private DocType $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
    }

    public function test_rows_are_entered_in_the_table_and_saved(): void
    {
        $this->post(self::BASE, ['values' => array_merge($this->defaults(), ['customer_name' => 'Jaff Home', 'items' => [
            ['item_name' => 'Fridge', 'qty' => '2', 'rate' => '600000'],
            ['item_name' => 'Fan', 'qty' => '1', 'rate' => '45000'],
        ]])])->assertSessionHasNoErrors();

        $order = Document::for($this->orders)->newQuery()->sole();
        $this->assertSame('1245000.000', $order->amount, 'The total comes from the lines, not the screen');
        $this->assertSame(['Fridge', 'Fan'], app(DocumentService::class)->rows($order, 'items')->pluck('item_name')->all());

        $this->get(self::BASE.'/'.$order->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('document.status.label', 'Draft')
            ->where('values.items.0.item_name', 'Fridge')
            ->where('values.items.1.item_name', 'Fan')
            ->etc());
    }

    public function test_a_row_error_appears_in_that_rows_cell(): void
    {
        $this->post(self::BASE, ['values' => array_merge($this->defaults(), ['customer_name' => 'Jaff Home', 'amount' => '1', 'items' => [
            ['item_name' => 'Fridge', 'qty' => '1', 'rate' => '1'],
            ['item_name' => 'Fan', 'qty' => 'two', 'rate' => '1'],
        ]])])->assertSessionHasErrors(['values.items.1.qty' => 'Qty in row 2 of Items must be a number, for example 1500 or 1500.250.']);
    }

    public function test_submit_cancel_and_amend_from_the_document_page(): void
    {
        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '10'], $this->admin);
        $url = self::BASE.'/'.$order->id;

        $this->get($url)->assertInertia(fn (Assert $page) => $page->has('steps.submit')->missing('steps.cancel')->etc());
        $this->post($url.'/submit', ['values' => ['notes' => 'Saved on submit']])->assertRedirect($url);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('document.status.label', 'Submitted')
            ->missing('steps.submit')->missing('steps.delete')->has('steps.cancel')
            ->etc());

        $this->assertSame('Saved on submit', $order->fresh()->notes, 'Unsaved edits are saved before submitting');
        $this->assertSame(DocStatus::Submitted, $order->fresh()->docstatus);

        $this->post($url.'/cancel')->assertRedirect($url);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('document.status.label', 'Cancelled')->has('steps.amend')->etc());

        $response = $this->post($url.'/amend');
        $copy = Document::for($this->orders)->newQuery()->where('amended_from', $order->id)->sole();
        $response->assertRedirect(self::BASE.'/'.$copy->id);
        $this->assertSame('ORD-0001-1', $copy->name);
    }

    public function test_submitted_documents_show_a_read_only_form(): void
    {
        $order = app(DocumentService::class)->submit(
            app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '10'], $this->admin),
        );

        $this->get(self::BASE.'/'.$order->id)->assertInertia(fn (Assert $page) => $page->where('editable', false)->etc());
        $this->put(self::BASE.'/'.$order->id, ['values' => ['customer_name' => 'Changed']])->assertRedirect();
        $this->assertSame('Jaff Home', $order->fresh()->customer_name);
    }

    public function test_a_refused_step_is_explained_and_changes_nothing(): void
    {
        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Blocked customer', 'amount' => '10'], $this->admin);

        $this->post(self::BASE.'/'.$order->id.'/submit')->assertRedirect();

        $this->assertSame('Blocked customer is over their credit limit.', session(NoticeDisplay::SESSION_KEY)[0]['title']);
        $this->assertSame(DocStatus::Draft, $order->fresh()->docstatus);
    }

    public function test_drafts_can_be_deleted_from_the_page(): void
    {
        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '10'], $this->admin);

        $this->delete(self::BASE.'/'.$order->id)->assertRedirect('/next/d/test_order');

        $this->assertFalse(Document::for($this->orders)->newQuery()->whereKey($order->id)->exists());
    }

    public function test_the_list_shows_and_filters_by_status(): void
    {
        $service = app(DocumentService::class);
        $service->submit($service->create($this->orders, ['customer_name' => 'Submitted one', 'amount' => '1'], $this->admin));
        $service->create($this->orders, ['customer_name' => 'Draft one', 'amount' => '1'], $this->admin);

        $list = $this->props(self::BASE.'?docstatus='.DocStatus::Submitted->value)['list'];
        $this->assertContains('docstatus', array_column($list['columns'], 'key'));
        $customer = array_search('customer_name', array_column($list['columns'], 'key'), true);
        $this->assertSame(['Submitted one'], array_column(array_column($list['rows'], 'cells'), $customer));
    }

    public function test_child_doc_types_are_not_in_the_navigation(): void
    {
        $labels = collect($this->props('http://acme.zanix.test/next')['sidebar'])->pluck('items')->flatten(1)->pluck('label')->all();

        $this->assertContains('Test Order', $labels);
        $this->assertNotContains('Test Order Item', $labels);
    }

    /** @return array<string, mixed> what the new form starts with */
    private function defaults(): array
    {
        return $this->props(self::BASE.'/new')['values'];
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
