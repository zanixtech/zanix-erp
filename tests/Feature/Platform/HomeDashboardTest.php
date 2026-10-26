<?php

namespace Tests\Feature\Platform;

use App\Dashboard\HomeFigures;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Widgets\BusinessOverviewWidget;
use App\Filament\App\Widgets\MissingRatesWidget;
use App\Filament\App\Widgets\SalesChartWidget;
use App\Filament\App\Widgets\ToDoWidget;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Accounting\AccountingTestCase;

class HomeDashboardTest extends AccountingTestCase
{
    private DocumentService $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
    }

    public function test_the_dashboard_shows_sales_what_is_owed_cash_and_to_dos(): void
    {
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'customer_name' => 'Jaff Home',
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
        $this->assertCount(12, $monthly);
        $this->assertSame(['100000.000', '0', '250000.000'], array_slice(array_values($monthly), -3));
        $this->assertSame(['overdue_invoices', 'drafts_purchase_invoice'], array_column($figures->todos(), 'key'), 'The old invoice is overdue; the bill is a draft');

        Livewire::test(BusinessOverviewWidget::class)->assertSee('Sales this month')->assertSee('IQD 250,000')->assertSee('IQD 350,000')->assertSee('IQD 75,000');
        Livewire::test(ToDoWidget::class)->assertSee('1 customer invoice is overdue.')->assertSee('1 draft purchase invoice is waiting to be submitted.');
        $this->assertTrue(SalesChartWidget::canView());
    }

    public function test_people_only_see_what_their_roles_allow(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->assertFalse(BusinessOverviewWidget::canView());
        $this->assertFalse(SalesChartWidget::canView());
        Livewire::test(ToDoWidget::class)->assertSee('Nothing waiting for you.');
    }

    public function test_each_person_arranges_their_own_dashboard(): void
    {
        $standard = (new Dashboard)->getWidgets();
        $this->assertContains(ToDoWidget::class, $standard);
        $this->assertLessThan(array_search(ToDoWidget::class, $standard), array_search(BusinessOverviewWidget::class, $standard), 'The figures come before the to-dos');

        $this->admin->forceFill(['dashboard' => ['order' => ['to_do', 'missing_rates'], 'hidden' => ['sales_chart']]])->save();
        $mine = (new Dashboard)->getWidgets();
        $this->assertSame([ToDoWidget::class, MissingRatesWidget::class], array_slice($mine, 0, 2));
        $this->assertNotContains(SalesChartWidget::class, $mine);
        $this->assertContains(BusinessOverviewWidget::class, $mine, 'Widgets not placed yet still show, after the placed ones');

        Livewire::test(Dashboard::class)->callAction('arrange', ['widgets' => [['key' => 'sales_chart', 'show' => true], ['key' => 'to_do', 'show' => false], ['key' => 'made_up', 'show' => true]]])->assertHasNoActionErrors();
        $this->assertSame(['order' => ['sales_chart', 'to_do'], 'hidden' => ['to_do']], $this->admin->refresh()->dashboard);
    }
}
