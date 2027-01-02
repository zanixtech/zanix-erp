<?php

namespace Tests\Feature\Selling;

use App\Metadata\AutoRepeat\AutoRepeatRunner;
use App\Metadata\DocumentService;
use App\Metadata\UserFormPreferences;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Notifications\InstalmentsDue;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sales invoice's own form design (Aga, 2027-01-02) and the rules that came with it. */
class SalesInvoiceScreenTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test/next/d/sales_invoice';

    private DocumentService $documents;

    private int $customer;

    private int $oil;

    private int $box;

    private int $warehouse;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
        $this->box = (int) DB::table('uoms')->where('uom_name', 'Box')->value('id');
        $piece = (int) DB::table('uoms')->where('uom_name', 'Piece')->value('id');
        $this->oil = $this->create('item', ['name' => 'OIL', 'item_name' => 'Sunflower oil', 'is_stock_item' => true, 'stock_uom_id' => $piece,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'uoms' => [['uom_id' => $this->box, 'conversion_factor' => '12']], 'barcodes' => [['barcode' => '6281234567890', 'uom_id' => $this->box]]])->id;
        $this->create('item_price', ['item_id' => $this->oil, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '2500']);
        $this->warehouse = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false])->value('id');
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $this->documents->submit($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays(20)->toDateString(),
            'items' => [['item_id' => $this->oil, 'qty' => '100', 't_warehouse_id' => $this->warehouse, 'basic_rate' => '2000']]]), $this->admin);
    }

    public function test_goods_given_free_leave_stock_at_no_charge_and_their_cost_goes_where_it_is_told(): void
    {
        $account = (int) DB::table('accounts')->where(['company_id' => $this->company->id, 'root_type' => 'Expense', 'is_group' => false])->where('id', '!=', $this->company->default_cogs_account_id)->value('id');
        $invoice = $this->draft(['free_goods_account_id' => $account], ['qty' => '20', 'free_qty' => '5']);

        $this->assertSame('50000.000', (string) $invoice->grand_total);
        $this->assertSame([['20.000000000', false], ['5.000000000', true]], $this->documents->rows($invoice, 'items')->map(fn ($r) => [(string) $r->qty, (bool) $r->is_given_free])->all());

        // Saving again makes the free line again, not twice; another quantity changes it.
        $rows = $this->documents->rows($invoice, 'items')->map->attributesToArray()->all();
        $this->assertCount(2, $this->documents->rows($this->documents->update($invoice, ['items' => $rows], $this->admin), 'items'));

        $this->documents->submit($invoice->refresh(), $this->admin);
        $this->assertSame('75.000000', (string) DB::table('bins')->where(['item_id' => $this->oil, 'warehouse_id' => $this->warehouse])->value('actual_qty'));
        $this->assertSame('10000.000', (string) DB::table('gl_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'account_id' => $account])->sum('debit'));
        $this->assertSame('40000.000', (string) DB::table('gl_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'account_id' => $this->company->default_cogs_account_id])->sum('debit'));
    }

    public function test_free_goods_can_be_in_another_unit_and_what_is_wrong_shows_on_the_line_typed(): void
    {
        $invoice = $this->draft([], ['qty' => '1', 'uom_id' => $this->box, 'free_qty' => '2', 'free_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')]);
        $this->assertSame(['12.000000000', '2.000000000'], $this->documents->rows($invoice, 'items')->map(fn ($r) => (string) $r->stock_qty)->all());

        $this->assertErrors(['items.0.free_qty' => 'Row 1: the free quantity can\'t be less than 0.'], fn () => $this->draft([], ['free_qty' => '-1']));
    }

    public function test_the_rest_is_due_when_the_invoice_says(): void
    {
        $this->assertSame(now()->addDays(30)->toDateString(), $this->draft(['pay_rest' => 'In 30 days'])->due_date->toDateString());
        $this->assertSame(now()->addDays(7)->toDateString(), $this->draft(['pay_rest' => 'In 7 days'])->due_date->toDateString());
        $this->assertSame(now()->addDays(12)->toDateString(), $this->draft(['pay_rest' => 'On a date', 'due_date' => now()->addDays(12)->toDateString()])->due_date->toDateString());
        $this->assertErrors(['pay_rest' => 'Add the payments: when each part is due and how much.'], fn () => $this->draft(['pay_rest' => 'In parts']));
    }

    public function test_planned_payments_become_the_schedule_and_must_add_up(): void
    {
        $parts = fn (string $second) => ['pay_rest' => 'In parts', 'paid_now_method_id' => $this->cash, 'paid_now_amount' => '5000', 'planned_payments' => [
            ['due_date' => now()->addDays(2)->toDateString(), 'payment_amount' => '8000'], ['due_date' => now()->addDays(40)->toDateString(), 'payment_amount' => $second]]];
        $invoice = $this->documents->submit($this->draft($parts('12000')), $this->admin);

        $this->assertSame([[now()->toDateString(), '5000.000', '0.000'], [now()->addDays(2)->toDateString(), '8000.000', '8000.000'], [now()->addDays(40)->toDateString(), '12000.000', '12000.000']],
            $this->documents->rows($invoice, 'payment_schedule')->map(fn ($r) => [$r->due_date->toDateString(), (string) $r->payment_amount, (string) $r->outstanding])->all());
        $this->assertSame([now()->addDays(40)->toDateString(), '20000.000'], [$invoice->refresh()->due_date->toDateString(), (string) $invoice->outstanding_amount]);

        $this->assertErrors(['planned_payments' => 'The planned payments are 18,000, but 20,000 is left to pay. Change them so they add up to it.'], fn () => $this->draft($parts('10000')));

        Notification::fake();
        $this->artisan('zanix:selling:remind-instalments')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, InstalmentsDue::class, 1);
    }

    public function test_a_recurring_invoice_gives_each_copy_as_many_days_to_pay(): void
    {
        $day = now()->subDays(10);
        $source = $this->draft(['posting_date' => $day->toDateString(), 'pay_rest' => 'In parts', 'planned_payments' => [
            ['due_date' => $day->copy()->addDays(2)->toDateString(), 'payment_amount' => '5000'], ['due_date' => $day->copy()->addDays(30)->toDateString(), 'payment_amount' => '20000']]]);
        $this->create('auto_repeat', ['reference_doctype' => 'sales_invoice', 'reference_name' => $source->name, 'frequency' => 'Monthly', 'start_date' => now()->toDateString()]);

        $this->assertSame(1, app(AutoRepeatRunner::class)->run(), (string) DB::table('auto_repeats')->value('last_error'));
        $copy = DocType::named('sales_invoice')->newDocumentQuery()->where('name', DB::table('auto_repeats')->value('last_created'))->firstOrFail();
        $this->assertSame([now()->addDays(2)->toDateString(), now()->addDays(30)->toDateString()], $this->documents->rows($copy, 'planned_payments')->map(fn ($r) => $r->due_date->toDateString())->all());
        $this->assertSame(now()->addDays(30)->toDateString(), $copy->due_date->toDateString());
    }

    public function test_stock_of_another_company_and_goods_in_transit_are_not_offered(): void
    {
        $other = $this->create('company', ['name' => 'Other', 'abbreviation' => 'OT', 'default_currency_id' => $this->company->default_currency_id]);
        $there = (int) DB::table('warehouses')->where(['company_id' => $other->id, 'is_group' => false, 'is_transit' => false])->value('id');
        DB::table('bins')->insert(['item_id' => $this->oil, 'warehouse_id' => $there, 'actual_qty' => '77', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('0', $this->getJson(self::APP.'/items?'.http_build_query(['q' => 'sunflower', 'values' => ['company_id' => $this->company->id, 'set_warehouse_id' => $there]]))->assertOk()->json('0.inStock'));

        $transit = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_transit' => true])->value('id');
        $this->expectException(ValidationException::class);
        $this->draft(['set_warehouse_id' => $transit]);
    }

    public function test_an_approval_is_for_the_invoice_the_manager_saw(): void
    {
        $cashier = $this->cashier();
        $invoice = $this->documents->create(DocType::named('sales_invoice'), $this->values([], ['discount_percentage' => '20']), $cashier);
        $this->actingAs($cashier);
        $info = $this->calculate($this->values([], ['discount_percentage' => '20']));
        $this->assertSame(['Row 1: a 20% discount is more than your 10% limit.'], $info['approval']['reasons']);

        $invoice = $this->documents->update($invoice, ['approval_pin' => '4321'], $cashier);
        $this->assertSame(['Manager Hawre', $info['approval']['key']], [$invoice->approved_by, $invoice->approved_for], 'What was worked out before saving is what is saved');

        // A remark is not what the manager approved; a bigger discount is.
        $this->assertSame('Manager Hawre', $this->documents->update($invoice->refresh(), ['remarks' => 'Call first'], $cashier)->approved_by);
        $row = ['id' => $this->documents->rows($invoice, 'items')->first()->id, 'item_id' => $this->oil, 'qty' => '10', 'discount_percentage' => '60'];
        $this->assertNull($this->documents->update($invoice->refresh(), ['items' => [$row]], $cashier)->approved_by);
        $this->assertErrors(['approval_pin' => null], fn () => $this->documents->submit($invoice->refresh(), $cashier));
    }

    public function test_goods_given_free_count_towards_the_discount_limit(): void
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier);
        $this->assertNull($this->calculate($this->values([], ['qty' => '20', 'free_qty' => '1']))['approval']);
        $this->assertNotNull($this->calculate($this->values([], ['qty' => '10', 'free_qty' => '5']))['approval']);
    }

    public function test_the_form_shows_what_goes_with_what_is_typed(): void
    {
        $this->documents->submit($this->draft(['posting_date' => now()->subDays(10)->toDateString(), 'due_date' => now()->subDays(3)->toDateString()], ['qty' => '2']), $this->admin);

        $info = $this->calculate($this->values(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '4000', 'additional_discount_percentage' => '10'], ['qty' => '10', 'free_qty' => '95', 'discount_percentage' => '20']));

        $this->assertSame([5000, 5000, 3], [(int) $info['customer']['owes'], (int) $info['customer']['late'], $info['customer']['lateDays']]);
        $this->assertSame(['25000.000', '5000.000', '2000.000', '7000.000'], [$info['totals']['before'], $info['totals']['lines'], $info['totals']['whole'], $info['totals']['discounts']]);
        $this->assertSame(['4000.000', '14000.000'], [$info['totals']['paid'], $info['totals']['left']]);
        $row = $info['rows'][0];
        $this->assertSame(['98', true, ['all' => '105', 'free' => '95']], [$row['stock'], $row['short'], $row['out']]);
        $this->assertSame(['Piece', 'Box'], array_column($row['item']['units'], 'name'));

        // The entries balance, and show what submitting posts.
        $entries = $info['entries'];
        $this->assertFalse($entries['posted']);
        $this->assertSame(array_sum(array_map('floatval', array_column($entries['rows'], 'debit'))), array_sum(array_map('floatval', array_column($entries['rows'], 'credit'))));
    }

    public function test_the_entries_shown_are_the_ones_posted(): void
    {
        $values = $this->values([], ['qty' => '10', 'free_qty' => '2']);
        $before = collect($this->calculate($values)['entries']['rows'])->sortBy('account')->values()->all();
        $invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $values, $this->admin), $this->admin);
        $after = $this->withoutVite()->get(self::APP."/{$invoice->id}")->assertOk()->inertiaProps('screen.info.entries');

        $this->assertTrue($after['posted']);
        $this->assertSame($before, collect($after['rows'])->sortBy('account')->values()->all());
    }

    public function test_what_goods_cost_is_only_shown_to_those_who_may_open_the_general_ledger(): void
    {
        $this->actingAs($this->cashier());
        $info = $this->calculate($this->values());
        $this->assertNull($info['entries']);
        $this->assertSame('Karwan Market', $info['customer']['name']);
    }

    public function test_items_are_found_by_name_and_by_barcode_with_stock_and_price(): void
    {
        $find = fn (string $q) => $this->getJson(self::APP.'/items?'.http_build_query(['q' => $q, 'values' => ['company_id' => $this->company->id, 'set_warehouse_id' => $this->warehouse]]))->assertOk()->json();

        [$hit] = $find('sunfl');
        $this->assertSame([$this->oil, 'Sunflower oil', '100', '2500', false], [$hit['id'], $hit['name'], $hit['inStock'], $hit['price'], $hit['scanned']]);
        [$hit] = $find('6281234567890');
        $this->assertSame([$this->box, true, '30000'], [$hit['uom'], $hit['scanned'], $hit['price']], 'A box\'s barcode sells a box');
        $this->assertSame([], $find('nothing like it'));
        $this->assertSame([], $find(''));

        $this->flushSession();
        $this->actingAs(app(UserManager::class)->create(['name' => 'Nobody', 'email' => 'nobody@acme.test', 'password' => 'secret-secret-1']));
        $this->getJson(self::APP.'/items?q=sunfl')->assertForbidden();
    }

    public function test_the_page_carries_the_design_and_other_forms_do_not(): void
    {
        $page = $this->withoutVite()->get(self::APP.'/new')->assertOk();
        $screen = $page->inertiaProps('screen');
        $this->assertSame('sales_invoice', $screen['name']);
        $this->assertContains($this->cash, array_column($screen['methods'], 'id'));
        $this->assertSame((int) $this->company->default_currency_id, $screen['currencies'][0]['id'], 'The company\'s currency first');
        $this->assertNull($this->get('http://acme.zanix.test/next/d/purchase_order/new')->assertOk()->inertiaProps('screen'));
    }

    public function test_my_form_hides_columns_and_sets_what_an_invoice_starts_with(): void
    {
        $parts = $this->withoutVite()->get(self::APP.'/my-form')->assertOk()->inertiaProps('parts');
        $free = collect($parts)->flatMap(fn ($p) => $p['options'])->firstWhere('key', 'free');
        $this->assertTrue($free['on']);

        $this->post(self::APP.'/my-form', ['hidden' => ['items.free_qty', 'items.free_uom_id', 'referral_code', 'currency_id'], 'defaults' => ['pay_rest' => 'In 30 days', 'paid_now_method_id' => $this->cash]])->assertSessionHasNoErrors();

        $page = $this->get(self::APP.'/new')->assertOk();
        $fields = collect($page->inertiaProps('layout'))->flatMap(fn ($tab) => $tab['sections'])->flatMap(fn ($s) => collect($s['columns'])->flatten(1));
        $this->assertNotContains('free_qty', array_column($fields->firstWhere('name', 'items')['rowFields'], 'name'));
        $this->assertNull($fields->firstWhere('name', 'referral_code'));
        $this->assertNotNull($fields->firstWhere('name', 'currency_id'), 'The design can\'t do without the currency');
        $this->assertSame(['In 30 days', (string) $this->cash], [$page->inertiaProps('values.pay_rest'), (string) $page->inertiaProps('values.paid_now_method_id')]);
        $this->assertContains('items.free_qty', app(UserFormPreferences::class)->hiddenFields($this->admin, DocType::named('sales_invoice')));

        $this->get('http://acme.zanix.test/next/d/purchase_order/my-form')->assertNotFound();
    }

    public function test_an_invoice_says_which_van_delivers_without_moving_its_stock(): void
    {
        $this->assertSame([], $this->withoutVite()->get(self::APP.'/new')->assertOk()->inertiaProps('screen.vans'));
        $switches = fn () => collect($this->get(self::APP.'/my-form')->assertOk()->inertiaProps('parts'))->flatMap(fn ($p) => array_column($p['options'], 'key'));
        $this->assertNotContains('van', $switches(), 'Nothing to choose without vans');

        $van = $this->create('warehouse', ['warehouse_name' => 'Van 1', 'company_id' => $this->company->id, 'is_van' => true, 'sales_rep' => 'Karwan'])->id;
        $this->assertSame([['id' => $van, 'name' => 'Van 1', 'rep' => 'Karwan', 'company' => $this->company->id]], $this->get(self::APP.'/new')->assertOk()->inertiaProps('screen.vans'));
        $this->assertContains('van', $switches());

        $invoice = $this->documents->submit($this->draft(['delivery_van_id' => $van]), $this->admin);
        $this->assertSame([$van, $this->warehouse], [(int) $invoice->delivery_van_id, (int) $invoice->set_warehouse_id]);
        $this->assertSame('90.000000', (string) DB::table('bins')->where(['item_id' => $this->oil, 'warehouse_id' => $this->warehouse])->value('actual_qty'), 'From the warehouse, not the van');
        $this->assertFalse(DB::table('bins')->where('warehouse_id', $van)->where('actual_qty', '!=', 0)->exists());
        $this->assertContains(['Delivery Van', 'Van 1'], array_map(fn ($d) => [$d['label'], $d['value']], $this->get(self::APP.'/'.$invoice->id)->assertOk()->inertiaProps('extras.summary.details')));

        $this->post(self::APP.'/my-form', ['hidden' => [], 'defaults' => ['delivery_van_id' => $van]])->assertSessionHasNoErrors();
        $this->assertSame((string) $van, (string) $this->get(self::APP.'/new')->assertOk()->inertiaProps('values.delivery_van_id'));

        try {
            $this->draft(['delivery_van_id' => $this->warehouse]);
            $this->fail('A warehouse that is not a van was taken');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delivery_van_id', $e->errors());
        }
    }

    public function test_the_key_of_an_approval_does_not_depend_on_how_numbers_are_written(): void
    {
        $key = fn (string $qty, string $rate) => SalesInvoiceController::approvalKey(['customer_id' => 1, 'items' => [['item_id' => 1, 'qty' => $qty, 'rate' => $rate]]]);
        $this->assertSame($key('1', '2500'), $key('1.000000', '2500.000'));
        $this->assertNotSame($key('1', '2500'), $key('1', '2400'));
    }

    /** @param array<string, mixed> $row */
    private function values(array $extra = [], array $row = []): array
    {
        return $extra + ['company_id' => $this->company->id, 'customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'update_stock' => true, 'set_warehouse_id' => $this->warehouse,
            'items' => [$row + ['item_id' => $this->oil, 'qty' => '10']]];
    }

    private function draft(array $extra = [], array $row = []): Document
    {
        return $this->documents->create(DocType::named('sales_invoice'), $this->values($extra, $row), $this->admin);
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }

    private function calculate(array $values): array
    {
        return $this->postJson(self::APP.'/calculate', ['values' => $values])->assertOk()->json('info');
    }

    /** Sells with at most 10% off; "4321" is the manager's PIN. */
    private function cashier(): User
    {
        $roles = app(RoleManager::class);
        $users = app(UserManager::class);
        $may = collect(['sales_invoice', 'customer', 'item'])->mapWithKeys(fn ($t) => [DocType::named($t)->id => ['read', 'write', 'create', 'submit']])->all();
        foreach (['Cashier' => ['10', false], 'Shop Manager' => [null, true]] as $name => [$limit, $approves]) {
            $role = $roles->create($name);
            $roles->setPermissions($role, $may);
            $roles->setControls($role, $limit, $approves);
            $made[$name] = $users->create(['name' => $approves ? 'Manager Hawre' : $name, 'email' => str($name)->slug().'@acme.test', 'password' => 'secret-secret-1']);
            $made[$name]->roles()->attach($role);
        }
        $made['Shop Manager']->forceFill(['approval_pin' => Hash::make('4321')])->save();

        return $made['Cashier'];
    }

    /** @param array<string, string|null> $expected field => its message, or null for any */
    private function assertErrors(array $expected, callable $write): void
    {
        try {
            $write();
        } catch (ValidationException $e) {
            foreach ($expected as $field => $message) {
                $this->assertArrayHasKey($field, $e->errors());
                $message === null || $this->assertSame($message, $e->errors()[$field][0]);
            }

            return;
        }
        $this->fail('It was accepted.');
    }
}
