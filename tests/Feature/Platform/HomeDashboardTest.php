<?php

namespace Tests\Feature\Platform;

use App\Dashboard\DashboardWidgets;
use App\Dashboard\HomeFigures;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Accounting\AccountingTestCase;

class HomeDashboardTest extends AccountingTestCase
{
    private const APP = 'http://acme.zanix.test';

    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
        $this->withoutVite();
    }

    public function test_the_dashboard_shows_sales_what_is_owed_cash_and_to_dos(): void
    {
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->value('id')], $this->admin)->id;
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->value('id')], $this->admin)->id;
        $service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $sale = fn (string $date, string $rate, ?string $due = null) => $this->documents->submit($this->documents->create(DocType::named('sales_invoice'),
            ['customer_id' => $customer, 'posting_date' => $date, 'due_date' => $due ?? $date, 'items' => [['item_id' => $service, 'qty' => '1', 'rate' => $rate]]], $this->admin), $this->admin);

        $sale(now()->toDateString(), '250000');
        $sale(now()->subMonthsNoOverflow(2)->toDateString(), '100000');
        $this->documents->create(DocType::named('purchase_invoice'), ['supplier_id' => $supplier, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $service, 'qty' => '1', 'rate' => '40000', 'expense_account_id' => $this->account('5100')->id]]], $this->admin);
        $this->documents->submit($this->journal([['1110', '75000', '0'], ['3900', '0', '75000']], ['posting_date' => now()->toDateString()]), $this->admin);

        $figures = new HomeFigures($this->admin);
        $this->assertSame('250000.000', $figures->sales(now()->startOfMonth()->toDateString(), now()->toDateString()));
        $this->assertSame('350000.000', $figures->outstanding('sales'));
        $this->assertSame('0', $figures->outstanding('purchase'), 'A draft bill is owed to nobody yet');
        $this->assertSame('75000.000', $figures->cashAndBank());
        $monthly = $figures->monthlySales();
        $this->assertCount(6, $monthly);
        $this->assertSame(['100000.000', '0', '250000.000'], array_slice(array_values($monthly), -3));
        $this->assertSame(['overdue_invoices', 'drafts_purchase_invoice'], array_column($figures->todos(), 'key'), 'The old invoice is overdue; the bill is a draft');

        $widgets = collect($this->home()['widgets'])->keyBy('key');
        $money = $widgets['business_overview']['data'];
        $this->assertSame(['Cash and bank' => '75,000', 'Customers owe you' => '350,000', 'You owe suppliers' => '0'], collect($money['parts'])->pluck('value', 'label')->all());
        $this->assertSame('100,000 of it is overdue', $money['parts'][1]['detail']);
        $this->assertSame('IQD 425,000', $money['settled']['value'], 'Cash, plus what is owed to us, less what we owe');
        $this->assertSame('IQD 250,000', $widgets['sales_chart']['data']['total']);

        $owes = $widgets['who_owes']['data'];
        $this->assertEquals(350000, array_sum(array_column($owes['buckets'], 'amount')), 'The parts add up to what customers owe');
        $this->assertSame([['Jaff Home', true, '100,000']], array_map(fn (array $c) => [$c['name'], $c['late'], $c['amount']], $owes['customers']), 'A late customer shows what is late');
        $this->assertStringEndsWith('?send=whatsapp', $owes['customers'][0]['remindUrl']);
        $this->assertSame(['1 customer invoice is overdue.', '1 draft purchase invoice is waiting to be submitted.'], array_column($widgets['to_do']['data']['items'], 'label'));
        $this->assertEquals([100000, 0, 250000], array_slice(array_column($widgets['sales_chart']['data']['months'], 'total'), -3));
    }

    public function test_people_only_see_what_their_roles_allow(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $widgets = collect($this->home()['widgets'])->keyBy('key');
        $this->assertSame(['to_do'], $widgets->keys()->all(), 'No figures and no sales chart');
        $this->assertSame([], $widgets['to_do']['data']['items'], 'Nothing waiting for you');
    }

    public function test_each_person_arranges_their_own_dashboard(): void
    {
        $standard = (new DashboardWidgets($this->admin))->arranged();
        $this->assertContains('to_do', $standard);
        $this->assertLessThan(array_search('to_do', $standard), array_search('business_overview', $standard), 'The money comes before the to-dos');

        $this->admin->forceFill(['dashboard' => ['order' => ['to_do', 'missing_rates'], 'hidden' => ['sales_chart']]])->save();
        $mine = (new DashboardWidgets($this->admin))->arranged();
        $this->assertSame(['to_do', 'missing_rates'], array_slice($mine, 0, 2));
        $shown = array_column($this->home()['widgets'], 'key');
        $this->assertNotContains('sales_chart', $shown);
        $this->assertContains('business_overview', $shown, 'Widgets not placed yet still show, after the placed ones');

        $this->post(self::APP.'/next/dashboard', ['widgets' => [['key' => 'sales_chart', 'show' => true], ['key' => 'to_do', 'show' => false], ['key' => 'made_up', 'show' => true]]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(['order' => ['sales_chart', 'to_do'], 'hidden' => ['to_do']], $this->admin->refresh()->dashboard);
    }

    /** @return array<string, mixed> the React home page's props */
    private function home(): array
    {
        $props = [];
        $this->get(self::APP.'/next')->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
