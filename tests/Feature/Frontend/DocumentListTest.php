<?php

namespace Tests\Feature\Frontend;

use App\Metadata\CustomFieldManager;
use App\Metadata\DocumentService;
use App\Models\NamingSeries;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Any doc type's list on the React screens: the same columns, search, filters, sorting and permissions as the Filament list (spec §4.2). */
class DocumentListTest extends MetadataTestCase
{
    private const LIST = 'http://acme.zanix.test/next/d/test_order';

    /** @var array<string, int> ids by customer */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $orders->id, 'pattern' => 'ORD-.####']);
        app(CustomFieldManager::class)->update($orders->field('company_id'), ['in_list_view' => true]);

        foreach ([['Paid one', '1234567.891', 'Paid', '2026-01-10'], ['Draft one', '1', 'Draft', '2026-02-01'], ['Zed', '2', 'Draft', '2026-03-01']] as [$customer, $amount, $status, $date]) {
            $this->ids[$customer] = app(DocumentService::class)->create($orders,
                ['company_id' => $this->company->id, 'customer_name' => $customer, 'amount' => $amount, 'status' => $status, 'posting_date' => $date], $this->admin)->getKey();
        }
    }

    public function test_the_list_shows_the_columns_from_the_metadata(): void
    {
        $this->get(self::LIST)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Documents/Index')
            ->where('docType', ['name' => 'test_order', 'label' => 'Test Order'])
            ->where('list.total', 3)
            ->where('createUrl', 'http://acme.zanix.test/d/test_order/new')
            ->where('filters.0.name', 'docstatus')
            ->etc());

        $list = $this->props()['list'];
        $this->assertSame(['name', 'docstatus', 'company_id', 'customer_name', 'posting_date', 'status', 'amount'], array_column($list['columns'], 'key'));
        $this->assertSame([$this->ids['Zed'], $this->ids['Draft one'], $this->ids['Paid one']], array_column($list['rows'], 'id'), 'Newest first');

        $paid = collect($list['rows'])->firstWhere('id', $this->ids['Paid one']);
        $this->assertSame([['label' => 'Draft', 'color' => 'gray'], 'Acme Trading', 'Paid one', '2026-01-10', 'Paid', '1,234,567.891'], array_slice($paid['cells'], 1));
        $this->assertSame('http://acme.zanix.test/d/test_order/'.$this->ids['Paid one'], $paid['url'], 'Opens on the current form until it moves');
    }

    public function test_search_filters_and_sorting(): void
    {
        $customers = fn (string $query) => array_map(fn ($row) => $row['cells'][3], $this->props(self::LIST.'?'.$query)['list']['rows']);

        $this->assertSame(['Paid one'], $customers('q=paid'));
        $this->assertSame(['Paid one'], $customers('status=Paid'));
        $this->assertSame(['Zed', 'Draft one'], $customers('posting_date__from=2026-02-01'));
        $this->assertSame(['Draft one'], $customers('posting_date__from=2026-02-01&posting_date__until=2026-02-28'));
        $this->assertSame(['Draft one', 'Paid one', 'Zed'], $customers('sort=customer_name'));
        $this->assertSame(['Zed', 'Paid one', 'Draft one'], $customers('sort=customer_name&dir=desc'));
        $this->assertSame(['Zed', 'Draft one', 'Paid one'], $customers('sort=amount'), 'Columns without an index don\'t sort');
        $this->assertSame([], $customers('docstatus=1'));
    }

    public function test_pages(): void
    {
        $this->get(self::LIST.'?per_page=7&page=2')->assertInertia(fn (Assert $page) => $page
            ->where('list.perPage', 25)->where('list.page', 2)->where('list.rows', [])->where('list.lastPage', 1)->etc());
    }

    public function test_only_the_lists_own_record_filters_can_be_searched(): void
    {
        $this->get(self::LIST.'/options/company_id?q=Acme')->assertOk()->assertJsonFragment(['value' => (string) $this->company->id, 'label' => 'Acme Trading']);
        $this->get(self::LIST.'/options/status')->assertNotFound();
    }

    public function test_child_and_unknown_doc_types_have_no_list(): void
    {
        $this->get('http://acme.zanix.test/next/d/test_order_item')->assertNotFound();
        $this->get('http://acme.zanix.test/next/d/nope')->assertNotFound();
    }

    public function test_people_without_read_permission_are_told_so(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::LIST)->assertForbidden();
        $this->get(self::LIST.'/options/company_id')->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function props(string $url = self::LIST): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
