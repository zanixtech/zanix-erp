<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentActions;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

/** The delivery note list in its own design (Aga, 2027-01-02). */
class DeliveryNoteListTest extends MetadataTestCase
{
    private const LIST = 'http://acme.zanix.test/next/d/delivery_note';

    private DocumentService $documents;

    private int $customer;

    private int $oil;

    private int $warehouse;

    private int $van;

    private Document $order;

    /** @var array<string, Document> */
    private array $notes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('is_group', false)->value('id')])->id;
        $this->oil = $this->create('item', ['item_group_id' => DB::table('item_groups')->where('is_group', false)->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
            'name' => 'OIL', 'item_name' => 'Oil', 'is_stock_item' => true])->id;
        $this->warehouse = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false])->value('id');
        $this->van = $this->create('warehouse', ['warehouse_name' => 'Van 1', 'company_id' => $this->company->id, 'is_van' => true, 'sales_rep' => 'Driver A'])->id;
        DB::table('companies')->where('id', $this->company->id)->update(['uses_delivery_notes' => true]);
    }

    public function test_an_empty_list_says_how_to_start(): void
    {
        $this->assertFalse($this->props()['list']['any']);
        $this->make();
        $this->assertTrue($this->props('?q=nothing-like-this')['list']['any']);
    }

    public function test_tabs_totals_rows_search_and_who_delivers(): void
    {
        $this->make();
        $props = $this->props();
        $this->assertSame(['all' => 6, 'drafts' => 1, 'on_way' => 2, 'to_invoice' => 1, 'invoiced' => 1, 'cancelled' => 1], $props['list']['tabs']);
        $this->assertSame([['code' => 'IQD', 'amount' => '3,000']], $props['list']['sum'], '3 of the 4 pieces that went out were taken');
        foreach (['drafts' => 'draft', 'to_invoice' => 'taken', 'invoiced' => 'invoiced', 'cancelled' => 'cancelled'] as $tab => $name) {
            $this->assertSame([$this->notes[$name]->id], array_column($this->props('?tab='.$tab)['list']['rows'], 'id'), $tab);
        }

        $rows = collect($props['list']['rows'])->keyBy('id');
        $of = fn (string $name, string ...$keys) => array_map(fn ($key) => $rows[$this->notes[$name]->id][$key], $keys);
        $this->assertSame(['on_way', $this->order->name, 'Van 1, Driver A', 'IQD 4,000'], $of('van', 'status', 'order', 'van', 'total'));
        $this->assertSame(['to_collect', null, null], $of('collect', 'status', 'order', 'van'));
        $this->assertSame(['to_invoice', 'IQD 3,000'], $of('taken', 'status', 'total'), 'Without what came back');
        $this->assertSame(['continue', 'confirm', 'confirm', 'invoice', 'print', null], array_map(fn ($name) => $rows[$this->notes[$name]->id]['action']['name'] ?? null, ['draft', 'van', 'collect', 'taken', 'invoiced', 'cancelled']));

        $this->assertCount(6, $this->props('?q=karwan')['list']['rows']);
        $this->assertSame([$this->notes['van']->id], array_column($this->props('?q='.urlencode($this->order->name))['list']['rows'], 'id'));
        $this->assertSame([$this->notes['van']->id], array_column($this->props('?van='.$this->van)['list']['rows'], 'id'));
        $this->assertCount(5, $this->props('?van=none')['list']['rows']);
        $this->assertSame($this->notes['taken']->id, $this->props('?tab=all&sort=grand_total&dir=asc')['list']['rows'][0]['id'] ?? null, 'Sorting works');
    }

    public function test_the_export_and_who_may_see_it(): void
    {
        $this->make();
        $lines = array_map(fn ($line) => str_getcsv($line), explode("\n", trim(substr($this->get(self::LIST.'/export?tab=to_invoice')->assertOk()->streamedContent(), 3))));
        $this->assertSame(['Delivery', 'Date', 'Customer', 'For order', 'Currency', 'Total', 'Who delivers', 'Status'], $lines[0]);
        $this->assertSame([2, 'Karwan Market', '3000.000', 'Customer collects', 'To invoice'], [count($lines), $lines[1][2], $lines[1][5], $lines[1][6], $lines[1][7]]);

        $role = app(RoleManager::class)->create('Reader');
        app(RoleManager::class)->setPermissions($role, [DocType::named('delivery_note')->id => ['read']]);
        $reader = app(UserManager::class)->create(['name' => 'Reader', 'email' => 'reader@acme.test', 'password' => 'secret-secret-1']);
        $this->flushSession();
        $this->actingAs($reader)->get(self::LIST)->assertForbidden();
        app(UserManager::class)->setRoles($reader, [$role->id]);
        $this->flushSession();
        $this->actingAs($reader->refresh());
        $this->assertEqualsCanonicalizing([null, 'print'], array_values(array_unique(array_map(fn ($r) => $r['action']['name'] ?? null, $this->props()['list']['rows']))), 'Reading may only print');
        $this->assertNull($this->props()['createUrl']);
    }

    private function make(): void
    {
        $submit = fn (Document $d) => $this->documents->submit($d, $this->admin)->refresh();
        $submit($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays(20)->toDateString(),
            'items' => [['item_id' => $this->oil, 'qty' => '100', 't_warehouse_id' => $this->warehouse, 'basic_rate' => '600']]]));
        $values = ['customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->warehouse, 'items' => [['item_id' => $this->oil, 'qty' => '4', 'rate' => '1000']]];
        $note = fn () => $this->create('delivery_note', $values);
        $this->order = $submit($this->create('sales_order', $values));
        $this->notes = ['draft' => $note(), 'van' => $submit($this->documents->update($this->act($this->order, 'makeDeliveryNote'), ['delivery_van_id' => $this->van], $this->admin)),
            'collect' => $submit($note()), 'taken' => $submit($note()), 'invoiced' => $submit($note()), 'cancelled' => $submit($note())];
        $this->act($this->notes['taken'], 'received', ['name' => 'Rebin', 'took' => 'part', 'back' => json_encode([$this->documents->rows($this->notes['taken'], 'items')->first()->id => ['qty' => '1']])]);
        $submit($this->act($this->notes['invoiced'], 'makeInvoice'));
        $this->documents->cancel($this->notes['cancelled'], $this->admin);
    }

    private function act(Document $document, string $name, array $answers = []): Document
    {
        $actions = app(DocumentActions::class);

        return $actions->run($actions->find($document->docType(), $document, $this->admin, $name), $document, $this->admin, $answers)[0];
    }

    private function props(string $query = ''): array
    {
        $page = $this->get(self::LIST.$query)->assertOk();

        return ['list' => $page->inertiaProps('list'), 'createUrl' => $page->inertiaProps('createUrl')];
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }
}
