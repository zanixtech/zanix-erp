<?php

namespace Tests\Feature\Frontend;

use App\Forms\Input;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use App\Models\User;
use App\Notices\NoticeDisplay;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;
use Tests\Feature\Metadata\TestOrderController;

/** Any doc type's form on the React screens: built from metadata, every write through DocumentService (spec §4.2). */
class DocumentFormTest extends MetadataTestCase
{
    private const BASE = 'http://acme.zanix.test/next/d/test_order';

    private DocType $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        TestOrderController::$actions = [];
        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
    }

    protected function tearDown(): void
    {
        TestOrderController::$actions = [];
        parent::tearDown();
    }

    public function test_the_new_form_is_laid_out_from_the_metadata(): void
    {
        $this->get(self::BASE.'/new?customer_name=Jaff%20Home')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Documents/Form')
            ->where('document', null)
            ->where('editable', true)
            ->where('values.customer_name', 'Jaff Home') // values in the address prefill the form
            ->where('values.status', 'Draft')
            ->where('values.posting_date', now()->toDateString())
            ->where('values.items', [])
            ->etc());

        $layout = $this->props(self::BASE.'/new')['layout'];
        $this->assertCount(1, $layout, 'No tab breaks: one tab');
        $this->assertSame([null, 'Totals'], array_column($layout[0]['sections'], 'label'));
        $this->assertSame(['company_id', 'customer_name', 'posting_date', 'status'], array_column($layout[0]['sections'][0]['columns'][0], 'name'));
        $this->assertSame([['value' => 'Draft', 'label' => 'Draft'], ['value' => 'Paid', 'label' => 'Paid'], ['value' => 'Cancelled', 'label' => 'Cancelled']],
            $layout[0]['sections'][0]['columns'][0][3]['options']);
        $items = collect($layout[0]['sections'][1]['columns'][0])->firstWhere('name', 'items');
        $this->assertSame(['item_name', 'qty', 'rate', 'amount'], array_column($items['columns'], 'name'));
        $this->assertTrue($items['columns'][3]['readOnly'], 'The amount is worked out by the document\'s rules');
    }

    public function test_saving_a_new_document_with_lines(): void
    {
        $response = $this->post(self::BASE, ['values' => $this->order() + ['items' => [
            ['item_name' => 'Rice', 'qty' => '2', 'rate' => '1500.5', '_key' => 'line-1'],
            ['item_name' => 'Oil', 'qty' => '1', 'rate' => '3000', 'amount' => '999'],
        ]]]);

        $order = Document::for($this->orders)->newQuery()->sole();
        $response->assertRedirect(self::BASE.'/'.$order->id);
        $this->assertSame('6001.000', (string) $order->amount, 'Totals from the document\'s rules, not the screen');
        $this->assertSame(['Rice', 'Oil'], app(DocumentService::class)->rows($order, 'items')->pluck('item_name')->all());
        $this->assertSame('3000.000', (string) app(DocumentService::class)->rows($order, 'items')[1]->amount, 'Read-only values typed in are ignored');
        $this->assertStringContainsString('saved', session(NoticeDisplay::SESSION_KEY)[0]['title']);
    }

    public function test_errors_come_back_at_the_field_and_the_line(): void
    {
        $this->from(self::BASE.'/new')->post(self::BASE, ['values' => ['customer_name' => '', 'amount' => '1', 'company_id' => $this->company->id,
            'items' => [['item_name' => 'Rice', 'qty' => 'two', 'rate' => '1']]]])
            ->assertRedirect(self::BASE.'/new')
            ->assertSessionHasErrors(['values.customer_name' => 'Customer Name is required. Enter a value for it.'])
            ->assertSessionHasErrors('values.items.0.qty');
        $this->assertSame(0, Document::for($this->orders)->newQuery()->count());
    }

    public function test_editing_keeps_the_lines_and_shows_link_titles(): void
    {
        $order = $this->create(['items' => [['item_name' => 'Rice', 'qty' => '2', 'rate' => '10']]]);
        $row = app(DocumentService::class)->rows($order, 'items')->sole();

        $this->get(self::BASE.'/'.$order->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('document.title', 'Jaff Home')
            ->where('document.status', ['label' => 'Draft', 'color' => 'gray'])
            ->where('labels.company_id', [(string) $this->company->id => 'Acme Trading'])
            ->where('values.items.0.id', $row->id)
            ->where('values.is_paid', false)
            ->where('editable', true)
            ->has('steps.submit')->has('steps.delete')->missing('steps.cancel')
            ->etc());

        $this->put(self::BASE.'/'.$order->id, ['values' => ['customer_name' => 'Jaff Home Ltd', 'items' => [['id' => $row->id, 'item_name' => 'Rice', 'qty' => '3', 'rate' => '10']]]])
            ->assertRedirect();
        $order->refresh();
        $this->assertSame(['Jaff Home Ltd', '30.000'], [$order->customer_name, (string) $order->amount]);
        $this->assertSame($row->id, app(DocumentService::class)->rows($order, 'items')->sole()->id, 'The same line, changed');
    }

    public function test_submit_cancel_amend_and_delete(): void
    {
        $order = $this->create();

        $this->post(self::BASE.'/'.$order->id.'/submit', ['values' => ['customer_name' => 'Jaff Home (checked)']])->assertRedirect(self::BASE.'/'.$order->id);
        $order->refresh();
        $this->assertSame([DocStatus::Submitted, 'Jaff Home (checked)'], [$order->docstatus, $order->customer_name], 'The draft is saved, then submitted');

        $this->get(self::BASE.'/'.$order->id)->assertInertia(fn (Assert $page) => $page->where('editable', false)->has('steps.cancel')->missing('steps.submit')->missing('steps.delete')->etc());
        $this->put(self::BASE.'/'.$order->id, ['values' => ['customer_name' => 'Changed']])->assertRedirect();
        $this->assertSame('Jaff Home (checked)', $order->refresh()->customer_name, 'A submitted document doesn\'t change');

        $this->post(self::BASE.'/'.$order->id.'/cancel')->assertRedirect();
        $this->assertSame(DocStatus::Cancelled, $order->refresh()->docstatus);

        $response = $this->post(self::BASE.'/'.$order->id.'/amend');
        $copy = Document::for($this->orders)->newQuery()->where('amended_from', $order->id)->sole();
        $response->assertRedirect(self::BASE.'/'.$copy->id);

        $this->delete(self::BASE.'/'.$copy->id)->assertRedirect('/next/d/test_order');
        $this->assertNull(Document::for($this->orders)->newQuery()->find($copy->id));
    }

    public function test_a_refused_step_is_explained_and_changes_nothing(): void
    {
        $order = $this->create(['customer_name' => 'Blocked customer']);

        $this->post(self::BASE.'/'.$order->id.'/submit')->assertRedirect();

        $this->assertSame(DocStatus::Draft, $order->refresh()->docstatus);
        $this->assertSame(['danger', 'Blocked customer is over their credit limit.'], [session(NoticeDisplay::SESSION_KEY)[0]['level'], session(NoticeDisplay::SESSION_KEY)[0]['title']]);
    }

    public function test_a_doc_types_own_button_asks_its_questions_first(): void
    {
        TestOrderController::$actions = [new DocumentAction('markPaid', 'Mark paid', 'heroicon-o-banknotes',
            fn (Document $d) => ! $d->is_paid,
            function (Document $d, User $u, array $data) {
                $d->forceFill(['is_paid' => true, 'notes' => 'Paid by '.$data['method']])->save();

                return $d;
            },
            'Marked as paid.',
            form: [Input::select('method', 'Paid by', ['Cash' => 'Cash', 'Bank' => 'Bank'])->required()])];
        $order = $this->create();

        $this->get(self::BASE.'/'.$order->id)->assertInertia(fn (Assert $page) => $page
            ->where('actions.0.name', 'markPaid')->where('actions.0.fields.0.name', 'method')->etc());

        $this->post(self::BASE.'/'.$order->id.'/actions/markPaid', ['data' => []])->assertSessionHasErrors(['data.method' => 'Paid by is required. Enter a value for it.']);
        $this->post(self::BASE.'/'.$order->id.'/actions/markPaid', ['data' => ['method' => 'Cash']])->assertRedirect();
        $this->assertSame([true, 'Paid by Cash'], [(bool) $order->refresh()->is_paid, $order->notes]);

        $this->post(self::BASE.'/'.$order->id.'/actions/markPaid', ['data' => ['method' => 'Cash']])->assertNotFound(); // no longer shown
        $this->post(self::BASE.'/'.$order->id.'/actions/nope')->assertNotFound();
    }

    public function test_every_doc_type_opens_its_new_form_and_its_list(): void
    {
        $failed = [];
        foreach (DocType::query()->where('is_child', false)->orderBy('name')->pluck('name') as $name) {
            foreach (["/next/d/{$name}/new", "/next/d/{$name}"] as $path) {
                $status = $this->get('http://acme.zanix.test'.$path)->status();
                $status === 200 || $failed[] = "{$path}: {$status}";
            }
        }

        $this->assertSame([], $failed);
    }

    public function test_link_fields_search_with_their_filters(): void
    {
        $this->get(self::BASE.'/links/company_id?q=Acme')->assertOk()->assertJsonFragment(['value' => (string) $this->company->id, 'label' => 'Acme Trading']);
        $this->get(self::BASE.'/links/customer_name')->assertNotFound();
        $this->get(self::BASE.'/links/item_name?table=items')->assertNotFound();
    }

    public function test_people_without_permission_are_told_so(): void
    {
        $order = $this->create();
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::BASE.'/new')->assertForbidden();
        $this->get(self::BASE.'/'.$order->id)->assertForbidden();
        $this->post(self::BASE, ['values' => $this->order()])->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function order(): array
    {
        return ['company_id' => $this->company->id, 'customer_name' => 'Jaff Home', 'posting_date' => now()->toDateString(), 'amount' => '1'];
    }

    private function create(array $values = []): Document
    {
        return app(DocumentService::class)->create($this->orders, array_merge($this->order(), $values), $this->admin);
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
