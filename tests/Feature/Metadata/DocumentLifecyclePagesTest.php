<?php

namespace Tests\Feature\Metadata;

use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\App\Pages\Documents\ListDocuments;
use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use Livewire\Livewire;

class DocumentLifecyclePagesTest extends MetadataTestCase
{
    private DocType $orders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
    }

    public function test_rows_are_entered_in_the_table_and_saved(): void
    {
        Livewire::test(CreateDocument::class, ['doctype' => 'test_order'])
            ->fillForm(['customer_name' => 'Jaff Home', 'items' => [
                ['item_name' => 'Fridge', 'qty' => '2', 'rate' => '600000'],
                ['item_name' => 'Fan', 'qty' => '1', 'rate' => '45000'],
            ]])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Document::for($this->orders)->newQuery()->sole();
        $this->assertSame('1245000.000', $order->amount);
        $this->assertSame(['Fridge', 'Fan'], app(DocumentService::class)->rows($order, 'items')->pluck('item_name')->all());

        Livewire::test(EditDocument::class, ['doctype' => 'test_order', 'id' => $order->id])
            ->assertSee('Status: Draft')
            ->assertSchemaStateSet(fn (array $state) => $this->assertSame(['Fridge', 'Fan'], array_column(array_values($state['items']), 'item_name')) ?? []);
    }

    public function test_a_row_error_appears_in_that_rows_cell(): void
    {
        $page = Livewire::test(CreateDocument::class, ['doctype' => 'test_order'])
            ->fillForm(['customer_name' => 'Jaff Home', 'amount' => '1', 'items' => [
                ['item_name' => 'Fridge', 'qty' => '1', 'rate' => '1'],
                ['item_name' => 'Fan', 'qty' => 'two', 'rate' => '1'],
            ]])
            ->call('create');

        $secondRowKey = array_keys($page->get('data.items'))[1];
        $page->assertHasErrors(["data.items.{$secondRowKey}.qty" => 'Qty in row 2 of Items must be a number, for example 1500 or 1500.250.']);
    }

    public function test_submit_cancel_and_amend_from_the_document_page(): void
    {
        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '10'], $this->admin);

        $page = Livewire::test(EditDocument::class, ['doctype' => 'test_order', 'id' => $order->id])
            ->assertActionVisible('submit')
            ->assertActionHidden('cancelDocument')
            ->fillForm(['notes' => 'Saved on submit'])
            ->callAction('submit')
            ->assertHasNoErrors()
            ->assertSee('Status: Submitted')
            ->assertActionHidden('submit')
            ->assertActionHidden('delete')
            ->assertActionVisible('cancelDocument');

        $this->assertSame('Saved on submit', $order->fresh()->notes, 'Unsaved edits are saved before submitting');
        $this->assertSame(DocStatus::Submitted, $order->fresh()->docstatus);

        $page->callAction('cancelDocument')->assertSee('Status: Cancelled')->assertActionVisible('amend');
        $page->callAction('amend');

        $copy = Document::for($this->orders)->newQuery()->where('amended_from', $order->id)->sole();
        $page->assertRedirect(EditDocument::getUrl(['doctype' => 'test_order', 'id' => $copy->id]));
        $this->assertSame('ORD-0001-1', $copy->name);
    }

    public function test_submitted_documents_show_a_read_only_form(): void
    {
        $order = app(DocumentService::class)->submit(
            app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '10'], $this->admin),
        );

        Livewire::test(EditDocument::class, ['doctype' => 'test_order', 'id' => $order->id])
            ->assertSchemaComponentExists('customer_name', checkComponentUsing: fn ($c) => $c->isDisabled())
            ->assertDontSee('Save changes');
    }

    public function test_a_refused_step_is_explained_and_changes_nothing(): void
    {
        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Blocked customer', 'amount' => '10'], $this->admin);

        Livewire::test(EditDocument::class, ['doctype' => 'test_order', 'id' => $order->id])
            ->callAction('submit')
            ->assertNotified('Blocked customer is over their credit limit.');

        $this->assertSame(DocStatus::Draft, $order->fresh()->docstatus);
    }

    public function test_drafts_can_be_deleted_from_the_page(): void
    {
        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '10'], $this->admin);

        Livewire::test(EditDocument::class, ['doctype' => 'test_order', 'id' => $order->id])
            ->callAction('delete')
            ->assertRedirect(ListDocuments::getUrl(['doctype' => 'test_order']));

        $this->assertFalse(Document::for($this->orders)->newQuery()->whereKey($order->id)->exists());
    }

    public function test_the_list_shows_and_filters_by_status(): void
    {
        $service = app(DocumentService::class);
        $service->submit($service->create($this->orders, ['customer_name' => 'Submitted one', 'amount' => '1'], $this->admin));
        $service->create($this->orders, ['customer_name' => 'Draft one', 'amount' => '1'], $this->admin);

        Livewire::test(ListDocuments::class, ['doctype' => 'test_order'])
            ->assertTableColumnExists('docstatus')
            ->filterTable('docstatus', DocStatus::Submitted->value)
            ->assertSee('Submitted one')
            ->assertDontSee('Draft one');
    }

    public function test_child_doc_types_are_not_in_the_navigation(): void
    {
        $labels = collect(ListDocuments::getNavigationItems())->map->getLabel()->all();

        $this->assertContains('Test Order', $labels);
        $this->assertNotContains('Test Order Item', $labels);
    }
}
