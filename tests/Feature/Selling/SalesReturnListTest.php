<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sales return list in its own design (Aga, 2027-01-02). */
class SalesReturnListTest extends MetadataTestCase
{
    private const LIST = 'http://acme.zanix.test/next/d/sales_return';

    private DocumentService $documents;

    private int $service;

    private int $cash;

    /** @var array<string, Document> */
    private array $returns = [];

    private Document $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->service = $this->create('item', ['name' => 'SRV', 'item_name' => 'Delivery', 'is_stock_item' => false, 'item_group_id' => DB::table('item_groups')->where('is_group', false)->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')])->id;
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
    }

    public function test_an_empty_list_says_how_to_start(): void
    {
        $this->assertFalse($this->props()['list']['any']);
        $this->make();
        $this->assertTrue($this->props('?q=nothing-like-this')['list']['any']);
    }

    public function test_tabs_totals_rows_search_and_filters(): void
    {
        $this->make();
        $props = $this->props();
        $this->assertSame(['all' => 5, 'drafts' => 1, 'debt' => 1, 'given' => 2, 'cancelled' => 1], $props['list']['tabs']);
        $this->assertSame([['code' => 'IQD', 'amount' => '6,000']], $props['list']['sum'], 'Submitted ones only');
        foreach (['drafts' => 'draft', 'debt' => 'debt', 'cancelled' => 'cancelled'] as $tab => $name) {
            $this->assertSame([$this->returns[$name]->id], array_column($this->props('?tab='.$tab)['list']['rows'], 'id'));
        }

        $rows = collect($props['list']['rows'])->keyBy('id');
        $row = fn (string $name) => $rows[$this->returns[$name]->id];
        $this->assertSame([$this->invoice->name, 'IQD 2,000', 'given', 'submitted', 'print'], [$row('given')['invoice']['name'], $row('given')['total'], $row('given')['money'], $row('given')['status'], $row('given')['action']['name']]);
        $this->assertSame([null, 'given'], [$row('receiptless')['invoice'], $row('receiptless')['money']]);
        $this->assertSame(['debt', 'continue', null], [$row('draft')['money'], $row('draft')['action']['name'], $row('cancelled')['action']]);

        $ids = fn (string $query) => array_column($this->props($query)['list']['rows'], 'id');
        $this->assertCount(4, $ids('?q='.$this->invoice->name), 'By the invoice');
        $this->assertCount(5, $ids('?q=karwan'));
        $this->assertSame([$this->returns['receiptless']->id], $ids('?receipt=without'));
        $this->assertCount(4, $ids('?receipt=with'));
        $filters = array_column($props['filters'], 'name');
        $this->assertSame(['posting_date__from', 'posting_date__until', 'receipt'], array_slice($filters, 0, 3));
        $this->assertNotContains('without_receipt', $filters);
    }

    public function test_the_export_and_who_may_see_it(): void
    {
        $this->make();
        $lines = array_map(fn ($line) => str_getcsv($line), explode("\n", trim(substr($this->get(self::LIST.'/export?tab=given')->assertOk()->streamedContent(), 3))));
        $this->assertSame(['Return', 'Date', 'Customer', 'For invoice', 'Currency', 'Total', 'The money', 'Status'], $lines[0]);
        $this->assertSame([['No receipt', '3000.000'], [$this->invoice->name, '2000.000']], [[$lines[1][3], $lines[1][5]], [$lines[2][3], $lines[2][5]]]);
        $this->post(self::LIST.'/columns', ['columns' => ['status', 'return_reason']])->assertRedirect();
        $this->assertSame([['status'], ['return_reason']], [$this->props()['list']['own'], array_column($this->props()['list']['columns'], 'key')]);

        $role = app(RoleManager::class)->create('Reader');
        app(RoleManager::class)->setPermissions($role, [DocType::named('sales_return')->id => ['read']]);
        $reader = app(UserManager::class)->create(['name' => 'Reader', 'email' => 'reader@acme.test', 'password' => 'secret-secret-1']);
        $this->flushSession();
        $this->actingAs($reader)->get(self::LIST)->assertForbidden();
        app(UserManager::class)->setRoles($reader, [$role->id]);
        $this->flushSession();
        $this->actingAs($reader->refresh());
        $row = collect($this->props()['list']['rows'])->firstWhere('id', $this->returns['given']->id);
        $this->assertNull($row['invoice']['url'], 'No link to an invoice they may not open');
        $this->assertNull($this->props()['createUrl']);
    }

    private function make(): void
    {
        $customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => self::uniquePhone(), 'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
        $this->invoice = $this->documents->submit($this->create('sales_invoice', ['company_id' => $this->company->id, 'customer_id' => $customer, 'posting_date' => now()->toDateString(), 'paid_now_method_id' => $this->cash, 'paid_now_amount' => '5000',
            'items' => [['item_id' => $this->service, 'qty' => '20', 'rate' => '1000']]]), $this->admin);
        $line = DB::table('sales_invoice_items')->where('parent_id', $this->invoice->id)->value('id');
        $return = fn (string $qty, array $extra = []) => $this->create('sales_return', $extra + ['company_id' => $this->company->id, 'customer_id' => $customer, 'return_against_id' => $this->invoice->id, 'posting_date' => now()->toDateString(),
            'items' => [['invoice_detail_id' => $line, 'item_id' => $this->service, 'qty' => $qty]]]);
        $submit = fn (Document $d) => $this->documents->submit($d, $this->admin)->refresh();
        $refund = ['refund_mode' => 'Refund', 'cash_first' => true, 'payment_method_id' => $this->cash];
        $this->admin->forceFill(['approval_pin' => Hash::make('9876')])->save();

        $this->returns = ['debt' => $submit($return('1')), 'given' => $submit($return('2', $refund)), 'cancelled' => $submit($return('4')),
            'receiptless' => $submit($this->create('sales_return', $refund + ['company_id' => $this->company->id, 'customer_id' => $customer, 'posting_date' => now()->toDateString(), 'without_receipt' => true, 'approval_pin' => '9876',
                'items' => [['item_id' => $this->service, 'qty' => '3', 'rate' => '1000']]])), 'draft' => $return('5')];
        $this->documents->cancel($this->returns['cancelled'], $this->admin);
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }

    /** @return array<string, mixed> */
    private function props(string $query = ''): array
    {
        return $this->get(self::LIST.$query)->assertOk()->assertInertia(fn ($page) => $page->component('Documents/SalesReturns')->etc())->inertiaProps();
    }
}
