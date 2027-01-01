<?php

namespace Tests\Feature\Platform;

use App\Dashboard\CashForecast;
use App\Dashboard\HomeFigures;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Accounting\AccountingTestCase;

/** The home page's cash forecast, safe level and search box (Aga's design, 2027-01-01). */
class CashForecastTest extends AccountingTestCase
{
    private const APP = 'http://acme.zanix.test';

    private int $customer;

    private int $supplier;

    private int $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->customer = $this->make('customer', ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home', 'customer_group_id' => DB::table('customer_groups')->value('id')])->id;
        $this->supplier = $this->make('supplier', ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading', 'supplier_group_id' => DB::table('supplier_groups')->value('id')])->id;
        $this->service = $this->make('item', ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')])->id;
        $this->submit($this->journal([['1110', '75000', '0'], ['3900', '0', '75000']], ['posting_date' => now()->toDateString()]));
    }

    public function test_money_comes_and_goes_on_the_day_it_is_due(): void
    {
        $this->sale('20000', 10);
        $this->sale('5000', -3);   // already late: nobody knows when it comes
        $this->sale('9000', 40);   // after the 30 days
        $this->bill('60000', 5);
        $this->bill('1000', -2);   // late: counts as paid today

        $run = (new CashForecast(new HomeFigures($this->admin)))->run();
        $on = fn (int $day) => $run['days'][$day]['balance'];
        $this->assertSame('75000.000', $run['start']);
        $this->assertSame(['74000.000', '74000.000', '14000.000', '14000.000', '34000.000', '34000.000'], [$on(0), $on(4), $on(5), $on(9), $on(10), $on(30)]);
        $this->assertSame(['date' => now()->addDays(5)->toDateString(), 'balance' => '14000.000'], $run['lowest']);
        $this->assertNull($run['short'], 'No safe level, and cash never runs out');

        $entries = $this->getJson(self::APP.'/next/cash-forecast')->assertOk()->json();
        $this->assertSame([['Ali Trading', false, '-1,000'], ['Ali Trading', false, '-60,000'], ['Jaff Home', true, '20,000']], array_map(fn (array $e) => [$e['party'], $e['in'], $e['amount']], $entries));
    }

    public function test_an_invoice_in_parts_comes_part_by_part(): void
    {
        $invoice = $this->sale('30000', 5);
        DB::table('payment_schedules')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->delete();
        foreach ([[1, 5, '10000'], [2, 20, '20000']] as [$idx, $day, $amount]) {
            DB::table('payment_schedules')->insert(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id, 'parent_field' => 'payment_schedule', 'idx' => $idx,
                'due_date' => now()->addDays($day)->toDateString(), 'invoice_portion' => '50', 'payment_amount' => $amount, 'outstanding' => $amount]);
        }

        $figures = new HomeFigures($this->admin);
        $days = (new CashForecast($figures))->run()['days'];
        $this->assertSame(['85000.000', '105000.000'], [$days[19]['balance'], $days[20]['balance']]);
        $this->assertSame('30000.000', $figures->outstanding('sales'), 'The parts are the invoice, not on top of it');
    }

    public function test_home_warns_below_the_safe_level_and_says_if_late_invoices_would_cover_it(): void
    {
        $this->sale('5000', -3);
        $this->bill('60000', 5);
        $this->post(self::APP.'/next/cash-forecast/safe-level', ['amount' => '-5'])->assertSessionHasErrors('amount');
        $this->post(self::APP.'/next/cash-forecast/safe-level', ['amount' => '18000'])->assertSessionHasNoErrors()->assertRedirect();

        $date = HomeFigures::day(now()->addDays(5)->toDateString());
        $forecast = $this->forecast();
        $this->assertSame("Lowest on {$date}: IQD 15,000", $forecast['headline']);
        $this->assertSame('That is 3,000 under your safe level. Collecting the 5,000 that is overdue would cover it.', $forecast['detail']);
        $this->assertSame("Cash dips below your safe level on {$date}. Your overdue invoice would cover it.", $forecast['warning']);

        $this->post(self::APP.'/next/cash-forecast/safe-level', ['amount' => null])->assertSessionHasNoErrors();
        $this->assertNull($this->forecast()['safeLevel']);
        $this->assertNull($this->forecast()['warning']);
    }

    public function test_only_those_who_see_the_cash_and_both_sides_see_the_forecast(): void
    {
        $seller = $this->person(['sales_invoice' => ['read', 'create'], 'customer' => ['read']]);
        $this->actingAs($seller);
        $this->getJson(self::APP.'/next/cash-forecast')->assertForbidden();
        $this->post(self::APP.'/next/cash-forecast/safe-level', ['amount' => '1'])->assertForbidden();

        $home = $this->home();
        $this->assertSame(['business_overview', 'to_do', 'sales_chart', 'who_owes'], array_column($home['widgets'], 'key'));
        $this->assertSame(['customers'], array_column($home['widgets'][0]['data']['parts'], 'key'));
        $this->assertNull($home['widgets'][0]['data']['settled'], 'A total without the cash would mislead');
        $this->assertSame(['New invoice'], array_column($home['actions'], 'label'));
    }

    public function test_the_money_strip_says_the_rate_and_the_other_currency(): void
    {
        $this->make('currency_exchange', ['rate_date' => now()->toDateString(), 'from_currency_id' => $this->currencyId('USD'), 'to_currency_id' => $this->currencyId('IQD'), 'exchange_rate' => '1500']);

        $money = collect($this->home()['widgets'])->firstWhere('key', 'business_overview')['data'];
        $this->assertSame("Totals in IQD at 1 USD = 1,500 IQD, today's rate", $money['rate']['text']);
        $this->assertStringContainsString('/next/d/currency_exchange/', $money['rate']['url']);
        $this->assertStringNotContainsString('/new', $money['rate']['url'], "Today's rate is there already: change it, don't add a second");
        $this->assertSame('About USD 50.00', $money['settled']['detail']);
    }

    public function test_the_search_box_finds_pages_people_and_documents(): void
    {
        $invoice = $this->sale('20000', 10);
        $find = fn (string $q) => collect($this->getJson(self::APP.'/next/search?'.http_build_query(['q' => $q]))->assertOk()->json())->mapWithKeys(fn (array $g) => [$g['label'] => $g['items']]);

        $this->assertSame([self::APP.'/next/d/customer/'.$this->customer], array_column($find('jaff')['Customer'], 'url'));
        $this->assertSame(self::APP.'/next/d/sales_invoice/'.$invoice->id, $find($invoice->name)['Sales Invoice'][0]['url']);
        $this->assertSame('Stock Balance', $find('stock b')['Pages'][0]['label']);
        $this->assertSame([], $find('j')->all(), 'One letter finds everything, so nothing is looked for');
        $this->assertSame([], $find('100%_')->all());

        $this->flushSession();
        $this->actingAs($this->person(['item' => ['read']]));
        $this->assertFalse($find('jaff')->has('Customer'));
        $this->assertTrue($find('install')->has('Item'));
    }

    public function test_reminding_a_customer_has_their_number_ready(): void
    {
        $invoice = $this->sale('5000', -3);
        DB::table('customers')->where('id', $this->customer)->update(['phone' => '07501234567']);
        $sent = $this->get(self::APP.'/next/d/sales_invoice/'.$invoice->id)->assertOk()->inertiaProps()['extras']['send']['whatsapp'];
        $this->assertSame('+9647501234567', $sent['phone']);
    }

    public function test_someone_limited_to_a_company_finds_only_its_documents(): void
    {
        $invoice = $this->sale('20000', 10);
        $other = $this->make('company', ['name' => 'Second', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('IQD')]);
        $seller = $this->person(['sales_invoice' => ['read']]);
        DB::table('user_restrictions')->insert(['user_id' => $seller->id, 'doc_type_id' => DocType::named('company')->id, 'value_id' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->flushSession();
        $this->actingAs($seller->refresh());

        $labels = array_column($this->getJson(self::APP.'/next/search?q='.$invoice->name)->assertOk()->json(), 'label');
        $this->assertNotContains('Sales Invoice', $labels);
    }

    private function make(string $docType, array $values): Document
    {
        return app(DocumentService::class)->create(DocType::named($docType), $values, $this->admin);
    }

    private function submit(Document $document): Document
    {
        return app(DocumentService::class)->submit($document, $this->admin);
    }

    /** An invoice due this many days from now (before today: late). */
    private function sale(string $rate, int $due): Document
    {
        return $this->submit($this->make('sales_invoice', ['customer_id' => $this->customer, 'posting_date' => now()->addDays(min($due, 0))->toDateString(), 'due_date' => now()->addDays($due)->toDateString(),
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]]]));
    }

    private function bill(string $rate, int $due): Document
    {
        return $this->submit($this->make('purchase_invoice', ['supplier_id' => $this->supplier, 'posting_date' => now()->addDays(min($due, 0))->toDateString(), 'due_date' => now()->addDays($due)->toDateString(),
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate, 'expense_account_id' => $this->account('5100')->id]]]));
    }

    /** @param  array<string, list<string>>  $permissions */
    private function person(array $permissions): User
    {
        $user = app(UserManager::class)->create(['name' => 'Person', 'email' => 'person@acme.test', 'password' => 'secret-secret-1']);
        $role = app(RoleManager::class)->create('Their role');
        app(RoleManager::class)->setPermissions($role, collect($permissions)->mapWithKeys(fn ($p, $name) => [DocType::named($name)->id => $p])->all());
        app(UserManager::class)->setRoles($user, [$role->id]);

        return $user->refresh();
    }

    /** @return array<string, mixed> */
    private function forecast(): array
    {
        return collect($this->home()['widgets'])->firstWhere('key', 'cash_forecast')['data'];
    }

    /** @return array<string, mixed> */
    private function home(): array
    {
        $props = [];
        $this->get(self::APP.'/next')->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}
