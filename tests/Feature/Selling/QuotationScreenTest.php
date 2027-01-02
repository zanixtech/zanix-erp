<?php

namespace Tests\Feature\Selling;

use App\Metadata\DefaultScope;
use App\Metadata\DocumentActions;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Models\DocType;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Printing\PrintContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** The quotation's own form design (Aga, 2027-01-02) and the rules that came with it. */
class QuotationScreenTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test/next/d/quotation';

    private DocumentService $documents;

    private int $customer;

    private int $oil;

    private int $box;

    private int $warehouse;

    private int $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
        $this->box = (int) DB::table('uoms')->where('uom_name', 'Box')->value('id');
        $this->oil = $this->create('item', ['name' => 'OIL', 'item_name' => 'Sunflower oil', 'is_stock_item' => true, 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'uoms' => [['uom_id' => $this->box, 'conversion_factor' => '12']]])->id;
        $this->list = (int) DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id');
        $this->create('item_price', ['item_id' => $this->oil, 'price_list_id' => $this->list, 'price_list_rate' => '2500']);
        $this->warehouse = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false])->value('id');
    }

    public function test_how_long_the_offer_is_good_for(): void
    {
        $until = fn (array $values) => $this->draft($values)->valid_till?->toDateString();
        $this->assertSame(now()->addDays(15)->toDateString(), $until(['valid_for' => '15 days']));
        $this->assertSame(now()->addDays(3)->addDays(7)->toDateString(), $until(['valid_for' => '7 days', 'posting_date' => now()->addDays(3)->toDateString()]), 'From the offer\'s date');
        $this->assertNull($until([]), 'The API says what it means');
        $this->assertSame('On a date', $this->draft(['valid_till' => now()->addDays(4)->toDateString()])->valid_for);
        $this->assertErrors(['valid_till' => 'The offer must end after its date.'], fn () => $this->draft(['valid_till' => now()->subDay()->toDateString()]));
        $this->assertErrors(['valid_till' => 'Choose the last day of the offer.'], fn () => $this->draft(['valid_for' => 'On a date']));
        $this->assertSame('15 days', $this->get(self::APP.'/new')->assertOk()->inertiaProps('values.valid_for'));
    }

    public function test_the_page_carries_the_design_with_stock_in_every_warehouse(): void
    {
        $other = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false, 'is_damaged' => false])->where('id', '!=', $this->warehouse)->value('id');
        foreach ([[$this->warehouse, '60'], [$other, '40']] as [$warehouse, $qty]) {
            $this->documents->submit($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays(2)->toDateString(),
                'items' => [['item_id' => $this->oil, 'qty' => $qty, 't_warehouse_id' => $warehouse, 'basic_rate' => '2000']]]), $this->admin);
        }
        $screen = $this->get(self::APP.'/new')->assertOk()->inertiaProps('screen');
        $this->assertSame(['quotation', 'draft'], [$screen['name'], $screen['info']['state']]);

        $ask = fn (string $qty) => $this->postJson(self::APP.'/calculate', ['values' => ['company_id' => $this->company->id, 'customer_id' => $this->customer, 'posting_date' => now()->toDateString(),
            'valid_for' => '30 days', 'items' => [['item_id' => $this->oil, 'qty' => $qty, 'free_qty' => '5']]]])->assertOk()->json('info');
        $info = $ask('95');
        $this->assertSame([['100', false, null], now()->addDays(30)->toDateString(), '237500.000'], [[$info['rows'][0]['stock'], $info['rows'][0]['short'], $info['rows'][0]['warehouse']], $info['validTill'], $info['totals']['before']]);
        $this->assertTrue($ask('96')['rows'][0]['short'], 'The free ones are needed too');

        $this->assertSame('100', $this->getJson(self::APP.'/items?q=sunfl&values[company_id]='.$this->company->id)->assertOk()->json('0.inStock'));
        $this->get(self::APP.'/my-form')->assertOk();
    }

    public function test_an_offer_to_someone_new_makes_them_a_customer_when_they_say_yes(): void
    {
        $this->assertErrors(['customer_id' => 'Choose a customer, or type the name of someone who isn\'t one yet.'], fn () => $this->draft(['customer_id' => null]));
        $this->assertNull($this->draft(['new_customer_name' => 'Ignored', 'new_customer_phone' => '0750'])->new_customer_phone, 'A customer already');

        $offer = $this->submitted(['customer_id' => null, 'new_customer_name' => 'New shop A', 'valid_for' => '15 days']);
        $print = app(PrintContext::class)->build($offer, 'en');
        $this->assertSame('New shop A', $print['party']['name']);
        $this->get(self::APP.'/'.$offer->id)->assertOk();
        $this->get(route('zanix.print', ['subdomain' => 'acme', 'doctype' => 'quotation', 'id' => $offer->id]))->assertOk()->assertSee('New shop A');

        $this->assertErrors(['data.phone' => 'Type their phone number first. Every customer has one.'], fn () => $this->act($offer, 'saidYes'));
        try {
            $this->act($offer->refresh(), 'saidYes', ['phone' => '+964 750 123 4567']);
            $this->fail('Karwan\'s phone');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('is already the phone of Karwan Market', $e->errors()['data.phone'][0]);
        }
        $this->assertSame('Open', $offer->refresh()->status);

        $this->act($offer, 'saidYes', ['phone' => '0770 555 1234']);
        $customer = DB::table('customers')->where('customer_name', 'New shop A')->first();
        $this->assertSame([(int) $customer->id, null, 'Said Yes'], [(int) $offer->refresh()->customer_id, $offer->new_customer_name, $offer->status]);

        $invoice = $this->act($offer, 'makeInvoice', ['warehouse' => (string) $this->warehouse]);
        $this->assertSame(['sales_invoice', (int) $customer->id], [$invoice->docType()->name, (int) $invoice->customer_id]);
    }

    public function test_the_answer_and_what_is_made_from_it(): void
    {
        $offer = $this->submitted();
        $state = fn () => $this->get(self::APP.'/'.$offer->id)->assertOk()->inertiaProps('screen.info');
        $this->assertSame(['waiting', []], [$state()['state'], $state()['made']]);

        $this->act($offer, 'saidNo', ['reason' => 'Price too high']);
        $this->assertSame(['Said No', 'Price too high', 'no'], [$offer->refresh()->status, $offer->refused_reason, $state()['state']]);
        $this->assertSame(['saidYes', 'changedTheirMind', 'changeOffer'], $this->steps($offer));
        $this->assertErrors(['data.reason' => 'Choose one of the reasons, or leave it at "Not said".'], fn () => $this->act($this->submitted(), 'saidNo', ['reason' => 'Because']));
        $this->assertNotEmpty(DocumentActivity::query()->where(['document_id' => $offer->id, 'doc_type_id' => $offer->docType()->id, 'action' => 'updated'])->get());

        $this->act($offer, 'changedTheirMind');
        $this->assertSame(['Open', null], [$offer->refresh()->status, $offer->refused_reason]);

        // Making the order says yes by itself; cancelling it later keeps the yes.
        $order = $this->act($offer, 'makeSalesOrder');
        $this->assertSame(['yes', [['type' => 'sales_order', 'name' => $order->name, 'draft' => true, 'url' => '/next/d/sales_order/'.$order->id]]], [$state()['state'], $state()['made']]);
        $this->documents->submit($order, $this->admin);
        $this->assertSame(['Ordered', 'done', []], [$offer->refresh()->status, $state()['state'], $this->steps($offer)]);
        $this->documents->cancel($order->refresh(), $this->admin);
        $this->assertSame('Said Yes', $offer->refresh()->status);
    }

    public function test_an_answer_given_meanwhile_is_not_overwritten(): void
    {
        $offer = $this->submitted();
        $stale = Document::for($offer->docType())->newQuery()->find($offer->id);
        $this->act($offer, 'saidNo');
        $this->assertErrors(['status' => 'Someone else has just changed this quotation. Open it again to see it as it is now.'], fn () => $this->act($stale, 'saidYes'));
    }

    public function test_an_expired_offer_is_renewed_or_priced_again(): void
    {
        $old = ['posting_date' => now()->subDays(20)->toDateString()];
        $offer = $this->submitted($old + ['valid_for' => '15 days'], ['discount_percentage' => '10', 'free_qty' => '1']);
        $this->assertSame('expired', $this->get(self::APP.'/'.$offer->id)->inertiaProps('screen.info.state'));
        $this->assertSame(['saidNo', 'giveMoreDays', 'changeOffer', 'useTodaysPrices'], $this->steps($offer));

        $this->act($offer, 'giveMoreDays');
        $this->assertSame([now()->addDays(7)->toDateString(), 'Open'], [$offer->refresh()->valid_till->toDateString(), $offer->status]);
        $this->assertContains('makeInvoice', $this->steps($offer));

        $second = $this->submitted($old + ['valid_for' => '15 days'], ['discount_percentage' => '10', 'free_qty' => '1']);
        DB::table('item_prices')->where('item_id', $this->oil)->update(['price_list_rate' => '3000']);
        $draft = $this->act($second, 'useTodaysPrices');
        $this->assertSame([2, 0, $second->id], [$second->refresh()->docstatus->value, $draft->docstatus->value, (int) $draft->amended_from]);
        $this->assertSame([now()->toDateString(), now()->addDays(15)->toDateString(), '27000.000', 'Draft'], [$draft->posting_date->toDateString(), $draft->valid_till->toDateString(), (string) $draft->grand_total, $draft->status]);
        $this->assertSame(['10.000000000', '1.000000000'], $this->documents->rows($draft, 'items')->map(fn ($r) => (string) $r->qty)->all(), 'The free line is made once');

        // A last day of its own keeps as many days; a price typed for goods outside the price list stays.
        $third = $this->submitted($old + ['valid_till' => now()->subDays(10)->toDateString()], ['rate' => '2000', 'item_id' => $this->service()]);
        $draft = $this->act($third, 'useTodaysPrices');
        $this->assertSame([now()->addDays(10)->toDateString(), '20000.000'], [$draft->valid_till->toDateString(), (string) $draft->grand_total]);
    }

    public function test_change_the_offer_makes_a_new_draft_and_keeps_the_old_one(): void
    {
        $offer = $this->submitted();
        $this->act($offer, 'saidNo', ['reason' => 'Price too high']);
        $draft = $this->act($offer->refresh(), 'changeOffer');
        $this->assertSame([2, 'Draft', null, $offer->name.'-1'], [$offer->refresh()->docstatus->value, $draft->status, $draft->refused_reason, $draft->name]);
        $this->assertSame('Open', $this->documents->submit($draft, $this->admin)->refresh()->status);
    }

    public function test_free_goods_the_discount_and_the_code_go_along(): void
    {
        $this->create('referral_code', ['code' => 'FRIEND2', 'company_id' => $this->company->id, 'discount_type' => 'Percentage', 'discount_value' => '2', 'reward_type' => 'None', 'source_type' => 'Campaign', 'source_name' => 'Friends']);
        $offer = $this->submitted(['discount_amount' => '5000', 'referral_code' => 'friend2'], ['qty' => '10', 'free_qty' => '2', 'free_uom_id' => $this->box]);
        $this->assertSame(['25000.000', '400.000', '19600.000'], [(string) $offer->total, (string) $offer->referral_discount, (string) $offer->grand_total]);

        $invoice = $this->act($offer, 'makeInvoice', ['warehouse' => (string) $this->warehouse]);
        $this->assertSame(['friend2', '400.000', '19600.000'], [$invoice->referral_code, (string) $invoice->referral_discount, (string) $invoice->grand_total]);
        $this->assertSame([['10.000000000', false], ['2.000000000', true]], $this->documents->rows($invoice, 'items')->map(fn ($r) => [(string) $r->qty, (bool) $r->is_given_free])->all());

        // An order has no code or free quantity of its own yet: the same total, and the free goods on their own line.
        $order = $this->act($offer->refresh(), 'makeSalesOrder');
        $this->assertSame(['5400.000', '19600.000'], [(string) $order->discount_amount, (string) $order->grand_total]);
        $this->assertSame([['10.000000000', false], ['2.000000000', true]], $this->documents->rows($order, 'items')->map(fn ($r) => [(string) $r->qty, (bool) $r->is_free_item])->all());

        $this->assertErrors(['referral_code' => 'There is no referral code "NOPE" in this company. Check the spelling.'], fn () => $this->draft(['referral_code' => 'NOPE']));
        $this->assertErrors(['items.0.free_qty' => 'Row 1: the free quantity can\'t be less than 0.'], fn () => $this->draft([], ['free_qty' => '-1']));
    }

    public function test_the_invoice_asks_where_the_goods_leave_from_only_when_nothing_says_it(): void
    {
        $offer = $this->submitted();
        $shop = $this->create('warehouse', ['name' => 'W-SHOP', 'warehouse_name' => 'A shop', 'company_id' => $this->company->id])->id;
        $asked = fn (Document $offer) => $this->get(self::APP.'/'.$offer->id)->inertiaProps('screen.info.warehouses');
        $this->assertSame($shop, $asked($offer)[0]['id']);
        $this->assertContains($this->warehouse, array_column($asked($offer), 'id'));
        $this->assertErrors(['data.warehouse' => 'Choose the warehouse the goods leave from.'], fn () => $this->act($offer, 'makeInvoice'));
        $this->assertSame('Open', $offer->refresh()->status, 'Nothing is answered when the invoice can\'t be made');

        // The one this user's invoices start with comes first.
        app(FieldDefaults::class)->set(DocType::named('sales_invoice'), 'set_warehouse_id', DefaultScope::User, $this->admin->id, (string) $this->warehouse);
        $this->assertSame($this->warehouse, $asked($offer)[0]['id']);
        $this->assertSame($this->warehouse, (int) $this->act($offer, 'makeInvoice', ['warehouse' => (string) $this->warehouse])->set_warehouse_id);

        // Services need none.
        $offer = $this->submitted([], ['item_id' => $this->service(), 'rate' => '1000']);
        $this->assertSame([], $asked($offer));
        $this->assertSame('sales_invoice', $this->act($offer, 'makeInvoice')->docType()->name);

        // Also in a company with delivery notes: no delivery follows an invoice made straight from the offer.
        $this->company->forceFill(['uses_delivery_notes' => true])->save();
        $invoice = $this->act($this->submitted(), 'makeInvoice', ['warehouse' => (string) $this->warehouse]);
        $this->assertTrue((bool) $invoice->update_stock);
    }

    public function test_an_approval_holds_only_for_what_the_manager_saw(): void
    {
        $seller = $this->seller();
        $this->admin->forceFill(['approval_pin' => Hash::make('4321')])->save();
        $this->flushSession();
        $this->actingAs($seller);

        $values = ['company_id' => $this->company->id, 'customer_id' => null, 'new_customer_name' => 'New shop B', 'posting_date' => now()->toDateString(), 'items' => [['item_id' => $this->oil, 'qty' => '10', 'free_qty' => '5']]];
        $approval = $this->postJson(self::APP.'/calculate', ['values' => $values])->assertOk()->json('info.approval');
        $this->assertStringContainsString('more than your 10% limit', $approval['reasons'][0]);

        $offer = $this->documents->create(DocType::named('quotation'), $values + ['approval_pin' => '4321'], $seller);
        $this->assertSame([$this->admin->name, $approval['key']], [$offer->approved_by, $offer->approved_for]);
        $offer = $this->documents->update($offer, ['items' => [['id' => $this->documents->rows($offer, 'items')->first()->id, 'free_qty' => '6']]], $seller);
        $this->assertNull($offer->approved_by);
        try {
            $this->documents->submit($offer, $seller);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('approval_pin', $e->errors());
        }

        // Without the right to cancel, a submitted offer can be answered but not changed.
        $sent = $this->documents->submit($this->documents->create(DocType::named('quotation'), ['customer_id' => $this->customer, 'items' => [['item_id' => $this->oil, 'qty' => '1']]] + $values, $seller), $seller)->refresh();
        $this->assertSame(['saidYes', 'saidNo'], $this->steps($sent, $seller));
        $this->postJson(self::APP."/{$sent->id}/actions/changeOffer")->assertNotFound();
        $this->post(self::APP."/{$sent->id}/actions/saidYes")->assertRedirect();
        $this->assertSame('Said Yes', $sent->refresh()->status);
    }

    private function seller(): User
    {
        $role = app(RoleManager::class)->create('Seller');
        app(RoleManager::class)->setPermissions($role, collect(['quotation', 'customer', 'item'])->mapWithKeys(fn ($t) => [DocType::named($t)->id => ['read', 'write', 'create', 'submit']])->all());
        app(RoleManager::class)->setControls($role, '10', false);
        $seller = app(UserManager::class)->create(['name' => 'Seller', 'email' => 'seller@acme.test', 'password' => 'secret-secret-1']);
        app(UserManager::class)->setRoles($seller, [$role->id]);

        return $seller->refresh();
    }

    private function service(): int
    {
        return $this->create('item', ['name' => 'SRV', 'item_name' => 'Fitting', 'is_stock_item' => false, 'item_group_id' => DB::table('item_groups')->where('is_group', false)->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')])->id;
    }

    private function draft(array $values = [], array $row = []): Document
    {
        return $this->create('quotation', $values + ['customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'items' => [$row + ['item_id' => $this->oil, 'qty' => '10']]]);
    }

    private function submitted(array $values = [], array $row = []): Document
    {
        return $this->documents->submit($this->draft($values, $row), $this->admin)->refresh();
    }

    private function act(Document $offer, string $name, array $answers = []): Document
    {
        $actions = app(DocumentActions::class);

        return $actions->run($actions->find($offer->docType(), $offer, $this->admin, $name), $offer, $this->admin, $answers)[0];
    }

    /** @return list<string> */
    private function steps(Document $offer, ?User $user = null): array
    {
        return array_column(app(DocumentActions::class)->available($offer->docType(), $offer, $user ?? $this->admin), 'name');
    }

    private function assertErrors(array $expected, callable $write): void
    {
        try {
            $write();
            $this->fail('Expected: '.json_encode($expected));
        } catch (ValidationException $e) {
            $this->assertSame($expected, array_map(fn ($m) => $m[0], array_intersect_key($e->errors(), $expected)), json_encode($e->errors()));
        }
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }
}
