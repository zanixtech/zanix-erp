<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sales invoice list in its own design (Aga, 2027-01-02). */
class SalesInvoiceListTest extends MetadataTestCase
{
    private const LIST = 'http://acme.zanix.test/next/d/sales_invoice';

    private DocumentService $documents;

    private int $karwan;

    private int $soran;

    private int $service;

    /** @var array<string, Document> */
    private array $invoices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->karwan = $this->customer('C-K', 'Karwan Market');
        $this->soran = $this->customer('C-S', 'Soran Store');
        $this->service = $this->create('item', ['name' => 'SRV', 'item_name' => 'Delivery', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id') ?? DB::table('item_groups')->where('is_group', false)->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')])->id;
        $cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $this->invoices = [
            'draft' => $this->invoice($this->karwan, '1000', submit: false),
            'unpaid' => $this->invoice($this->karwan, '2000', ['due_date' => now()->addDays(5)->toDateString()]),
            'part' => $this->invoice($this->soran, '3000', ['due_date' => now()->addDays(5)->toDateString(), 'paid_now_method_id' => $cash, 'paid_now_amount' => '1000']),
            'late' => $this->invoice($this->soran, '4000', ['posting_date' => now()->subDays(10)->toDateString(), 'due_date' => now()->subDays(3)->toDateString()]),
            'paid' => $this->invoice($this->karwan, '5000', ['paid_now_method_id' => $cash]),
            'review' => $this->invoice($this->karwan, '6000', ['paid_now_method_id' => $cash]),
            'cancelled' => $this->invoice($this->karwan, '7000'),
        ];
        DB::table('sales_invoices')->where('id', $this->invoices['review']->id)->update(['pos_review' => 'Sold after the stock was gone.']);
        $this->documents->cancel($this->invoices['cancelled']);
    }

    public function test_the_tabs_count_what_they_hold_and_the_total_is_of_every_invoice_found(): void
    {
        $list = $this->props()['list'];
        $this->assertSame(['all' => 7, 'collect' => 3, 'late' => 1, 'drafts' => 1, 'review' => 1, 'paid' => 2, 'cancelled' => 1], $list['tabs']);
        $this->assertSame([['code' => 'IQD', 'amount' => '8,000']], $list['left'], '2,000 + 2,000 left of 3,000 + 4,000; not the draft');

        foreach (['collect' => ['late', 'part', 'unpaid'], 'late' => ['late'], 'drafts' => ['draft'], 'review' => ['review'], 'paid' => ['review', 'paid'], 'cancelled' => ['cancelled']] as $tab => $expected) {
            $found = $this->props('?tab='.$tab)['list'];
            $this->assertSame(array_map(fn ($name) => $this->invoices[$name]->id, $expected), array_column($found['rows'], 'id'), $tab);
            $this->assertSame(count($expected), $found['total']);
            $this->assertSame(7, $found['tabs']['all'], 'The other tabs keep their counts');
        }
        $this->assertSame('4,000', $this->props('?tab=late')['list']['left'][0]['amount']);
    }

    public function test_each_row_says_where_it_stands_and_the_next_step(): void
    {
        $rows = collect($this->props()['list']['rows'])->keyBy('id');
        $row = fn (string $name) => $rows[$this->invoices[$name]->id];
        $url = fn (string $name) => '/next/d/sales_invoice/'.$this->invoices[$name]->id;

        foreach (['draft' => 'continue', 'unpaid' => 'receive', 'part' => 'receive', 'late' => 'receive', 'paid' => 'print', 'review' => 'review', 'cancelled' => null] as $name => $action) {
            $this->assertSame([$name, $action], [$row($name)['status'], $row($name)['action']['name'] ?? null]);
        }
        $this->assertSame($url('late').'?do=addPayment', $row('late')['action']['url']);
        $this->assertSame(['IQD 3,000', 'IQD 2,000', 'Soran Store'], [$row('part')['total'], $row('part')['left'], $row('part')['customer']]);
        $this->assertSame([3, null, null], [$row('late')['lateDays'], $row('paid')['due'], $row('draft')['left']]);
        $action = collect($this->get(self::LIST.'/'.$this->invoices['late']->id.'?do=addPayment')->assertOk()->inertiaProps('actions'))->firstWhere('name', 'addPayment');
        $this->assertNotEmpty($action['fields'], 'Receive has its questions to ask');
    }

    public function test_a_sale_in_parts_is_late_once_one_part_is(): void
    {
        $invoice = $this->invoice($this->karwan, '9000', ['posting_date' => now()->subDays(20)->toDateString(), 'pay_rest' => 'In parts', 'planned_payments' => [
            ['due_date' => now()->subDays(2)->toDateString(), 'payment_amount' => '4000'], ['due_date' => now()->addDays(20)->toDateString(), 'payment_amount' => '5000']]]);

        $row = collect($this->props('?tab=late')['list']['rows'])->firstWhere('id', $invoice->id);
        $this->assertSame(['late', 2], [$row['status'], $row['lateDays']]);

        // An imported invoice can have parts that don't add up to what is owed: its own due date counts, as on Home.
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['outstanding_amount' => '5000', 'due_date' => now()->addDays(20)->toDateString()]);
        $this->assertNotContains($invoice->id, array_column($this->props('?tab=late')['list']['rows'], 'id'));
        $row = collect($this->props()['list']['rows'])->firstWhere('id', $invoice->id);
        $this->assertSame([0, now()->addDays(20)->toDateString()], [$row['lateDays'], $row['due']]);
    }

    public function test_searching_filtering_and_sorting(): void
    {
        $ids = fn (string $query) => array_column($this->props($query)['list']['rows'], 'id');
        $of = fn (string ...$names) => array_map(fn ($n) => $this->invoices[$n]->id, $names);

        $this->assertSame($of('late', 'part'), $ids('?q=soran'), 'By the customer');
        $this->assertSame($of('late'), $ids('?q='.$this->invoices['late']->name), 'By the number');
        $this->assertSame(['all' => 2, 'late' => 1], array_intersect_key($this->props('?q=soran')['list']['tabs'], ['all' => 1, 'late' => 1]), 'The tabs count what was found');
        $this->assertSame($of('late'), $ids('?posting_date__until='.now()->subDay()->toDateString()));
        $this->assertSame($of('late', 'part'), $ids('?customer_id='.$this->soran), 'As the customer page links here');
        $this->assertSame($of('late', 'draft', 'part', 'unpaid', 'cancelled', 'review', 'paid'), $ids('?sort=due_date'), 'Those with nothing due come last');
        $this->assertSame($of('part', 'unpaid', 'draft', 'late', 'cancelled', 'review', 'paid'), $ids('?sort=due_date&dir=desc'));
        $this->assertSame([], $ids('?tab=cancelled&q=soran'));
        $filters = fn (string $query) => array_column($this->props($query)['filters'], 'name');
        $this->assertSame(['posting_date__from', 'posting_date__until'], array_slice($filters(''), 0, 2));
        $this->assertNotContains('status', $filters(''));
        $this->assertContains('status', $filters('?status=Paid'), 'An older link shows what it filters');
    }

    public function test_each_user_chooses_their_columns(): void
    {
        $shown = fn () => [$this->props()['list']['own'], array_column($this->props()['list']['columns'], 'key')];
        $this->assertSame([['due_date', 'grand_total', 'outstanding_amount', 'status'], []], $shown());

        $this->post(self::LIST.'/columns', ['columns' => ['status', 'sales_person_id', 'grand_total', 'approval_pin', 'nope']])->assertRedirect();
        $this->assertSame([['grand_total', 'status'], ['sales_person_id']], $shown(), 'Only what is offered');

        $this->post(self::LIST.'/columns', ['columns' => null])->assertRedirect();
        $this->assertSame([], $shown()[1]);
        $this->assertNull($this->admin->refresh()->list_columns);
    }

    public function test_the_export_has_every_invoice_found_with_exact_amounts(): void
    {
        $csv = $this->get(self::LIST.'/export?tab=collect')->assertOk()->streamedContent();
        $lines = array_map(fn ($line) => str_getcsv($line), explode("\n", trim(substr($csv, 3))));

        $this->assertSame(['Invoice', 'Date', 'Customer', 'Due', 'Currency', 'Total', 'Left to pay', 'Status'], $lines[0]);
        $this->assertCount(4, $lines);
        $this->assertSame([$this->invoices['part']->name, 'Soran Store', 'IQD', '3000.000', '2000.000', 'Part paid'], [$lines[2][0], $lines[2][2], $lines[2][4], $lines[2][5], $lines[2][6], $lines[2][7]]);
    }

    public function test_people_see_only_what_they_may(): void
    {
        $this->actingAs($this->person([]));
        foreach (['', '/export'] as $path) {
            $this->get(self::LIST.$path)->assertForbidden();
        }
        $this->post(self::LIST.'/columns', ['columns' => []])->assertForbidden();

        $this->flushSession();
        $clerk = $this->person(['sales_invoice' => ['read'], 'customer' => ['read']]);
        DB::table('user_restrictions')->insert(['user_id' => $clerk->id, 'doc_type_id' => DocType::named('customer')->id, 'value_id' => $this->soran, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($clerk);
        $props = $this->props();
        $this->assertSame(2, $props['list']['tabs']['all'], 'The counts too');
        $this->assertSame('6,000', $props['list']['left'][0]['amount']);
        $this->assertSame([null, null], array_column($props['list']['rows'], 'action'), 'They may not record payments');
        $this->assertNull($props['createUrl']);
        $this->assertNull($props['customizeUrl']);
        $this->assertStringNotContainsString('Karwan', $this->get(self::LIST.'/export')->streamedContent());
    }

    /** @param array<string, list<string>> $permissions */
    private function person(array $permissions): User
    {
        $user = app(UserManager::class)->create(['name' => 'Clerk', 'email' => uniqid().'@acme.test', 'password' => 'secret-secret-1']);
        if ($permissions) {
            $role = app(RoleManager::class)->create('Reader '.uniqid());
            app(RoleManager::class)->setPermissions($role, collect($permissions)->mapWithKeys(fn ($p, $name) => [DocType::named($name)->id => $p])->all());
            app(UserManager::class)->setRoles($user, [$role->id]);
        }

        return $user;
    }

    private function customer(string $code, string $name): int
    {
        return $this->create('customer', ['name' => $code, 'customer_name' => $name, 'phone' => self::uniquePhone(),
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
    }

    private function invoice(int $customer, string $amount, array $extra = [], bool $submit = true): Document
    {
        $invoice = $this->create('sales_invoice', $extra + ['company_id' => $this->company->id, 'customer_id' => $customer, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $amount]]]);

        return $submit ? $this->documents->submit($invoice, $this->admin)->refresh() : $invoice;
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }

    /** @return array<string, mixed> */
    private function props(string $query = ''): array
    {
        return $this->get(self::LIST.$query)->assertOk()->assertInertia(fn ($page) => $page->component('Documents/SalesInvoices')->etc())->inertiaProps();
    }
}
