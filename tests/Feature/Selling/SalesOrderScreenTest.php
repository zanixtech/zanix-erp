<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentActions;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sales order's own form design (Aga, 2027-01-02): when it is wanted, its deposit, how far it is, and closing it. */
class SalesOrderScreenTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test/next/d/sales_order';

    private DocumentService $documents;

    private int $customer;

    private int $oil;

    private int $cash;

    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
        $this->oil = $this->create('item', ['name' => 'OIL', 'item_name' => 'Sunflower oil', 'is_stock_item' => true, 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id')])->id;
        $this->create('item_price', ['item_id' => $this->oil, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '1000']);
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $this->warehouse = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false])->value('id');
        DB::table('companies')->where('id', $this->company->id)->update(['uses_delivery_notes' => true]);
        $this->documents->submit($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays(5)->toDateString(),
            'items' => [['item_id' => $this->oil, 'qty' => '100', 't_warehouse_id' => $this->warehouse, 'basic_rate' => '600']]]), $this->admin);
    }

    public function test_when_the_customer_wants_it(): void
    {
        $by = fn (array $values) => $this->draft($values)->delivery_date?->toDateString();
        $this->assertSame(now()->addDay()->toDateString(), $by(['deliver_in' => 'Tomorrow']));
        $this->assertSame(now()->addDays(2 + 7)->toDateString(), $by(['deliver_in' => 'In 7 days', 'posting_date' => now()->addDays(2)->toDateString()]), 'From the order\'s date');
        $this->assertNull($by([]), 'The API says what it means');
        $this->assertSame('On a date', $this->draft(['delivery_date' => now()->addDays(4)->toDateString()])->deliver_in);
        $this->assertErrors(['delivery_date' => 'The delivery date can\'t be before the order date.'], fn () => $this->draft(['delivery_date' => now()->subDay()->toDateString()]));
        $this->assertErrors(['delivery_date' => 'Choose the day the customer wants the goods.'], fn () => $this->draft(['deliver_in' => 'On a date']));

        $page = $this->get(self::APP.'/new')->assertOk();
        $this->assertSame(['sales_order', 'draft', 'In 3 days'], [$page->inertiaProps('screen.name'), $page->inertiaProps('screen.info.state'), $page->inertiaProps('values.deliver_in')]);
        $this->assertContains($this->cash, array_column($page->inertiaProps('screen.methods'), 'id'));
        $info = $this->postJson(self::APP.'/calculate', ['values' => ['company_id' => $this->company->id, 'customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'deliver_in' => 'In 3 days', 'set_warehouse_id' => $this->warehouse,
            'items' => [['item_id' => $this->oil, 'qty' => '99', 'free_qty' => '2']]]])->assertOk()->json('info');
        $this->assertSame([now()->addDays(3)->toDateString(), true], [$info['deliverBy'], $info['rows'][0]['short']], 'The free ones are needed too');
        $this->getJson(self::APP.'/items?q=sunfl&values[company_id]='.$this->company->id)->assertOk()->assertJsonPath('0.id', $this->oil);
        $this->get(self::APP.'/my-form')->assertOk();
    }

    public function test_the_deposit_is_the_customers_credit_and_comes_off_the_invoices(): void
    {
        $this->assertErrors(['paid_now_amount' => 'The deposit is more than the order.'], fn () => $this->draft(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '10001']));
        $this->assertErrors(['paid_now_amount' => 'Type the deposit, or choose "No".'], fn () => $this->draft(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '0']));
        $this->assertErrors(['paid_now_method_id' => 'Choose how the deposit was paid.'], fn () => $this->draft(['paid_now_amount' => '100']));

        $order = $this->draft(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '5000']);
        $this->assertSame(0, DB::table('payment_entries')->count(), 'Nothing before it is submitted');
        $order = $this->documents->submit($order, $this->admin)->refresh();
        $payment = $this->payment();
        $this->assertSame([1, 'Receive', '5000.000', $order->name], [$payment->docstatus, $payment->payment_type, $payment->unallocated_amount, $payment->paid_with]);
        $this->assertSame('-5000.000', $this->owes());

        // Two parts: 4,000 is covered by it, and the rest of it comes off the second.
        $first = $this->part($order, '4');
        $this->assertSame('4000.000', (string) $first->deposit_amount);
        $first = $this->documents->submit($first, $this->admin)->refresh();
        $this->assertSame(['0.000', '4000.000'], [(string) $first->outstanding_amount, $this->payment()->advance_used]);
        $info = $this->get(self::APP.'/'.$order->id)->assertOk()->inertiaProps('screen.info.order');
        $this->assertSame(['5000', '1000', [$first->name]], [$info['deposit']['amount'], $info['deposit']['left'], $info['deposit']['usedOn']]);
        $this->assertSame(40, $info['invoiced']['percent']);

        $second = $this->act($order->refresh(), 'makeInvoice');
        $this->assertSame(['6000.000', '1000.000'], [(string) $second->grand_total, (string) $second->deposit_amount]);
        $deposit = $this->get("http://acme.zanix.test/next/d/sales_invoice/{$second->id}")->assertOk()->inertiaProps('screen.info.deposit');
        $this->assertSame(['1000', [$order->name], null], [$deposit['amount'], $deposit['orders'], $deposit['otherRate']]);
        $this->assertErrors(['paid_now_amount' => 'The deposit already pays part of this invoice, so 1000.000 is too much. Lower the amount paid now.'],
            fn () => $this->documents->update($second, ['paid_now_method_id' => $this->cash, 'paid_now_amount' => '6000'], $this->admin));
        // "All of it now" is all the deposit doesn't pay.
        $second = $this->documents->submit($this->documents->update($second->refresh(), ['paid_now_method_id' => $this->cash], $this->admin), $this->admin)->refresh();
        $this->assertSame(['0.000', '0.000'], [(string) $second->outstanding_amount, $this->owes()]);
        $this->assertSame('5000.000', (string) DB::table('payment_entries')->where('paid_with_type', 'sales_invoice')->value('total_paid'));

        // Cancelling an invoice gives its part back to the deposit.
        $this->documents->cancel($second, $this->admin);
        $this->assertSame('4000.000', $this->payment()->advance_used);
        $this->assertErrors(['docstatus' => "This order was already delivered or billed ({$first->name}). Cancel those first."], fn () => $this->documents->cancel($order->refresh(), $this->admin));
        $this->documents->cancel($first->refresh(), $this->admin);
        $this->documents->cancel($order->refresh(), $this->admin);
        $this->assertSame([2, '0.000'], [$this->payment()->docstatus, $this->owes()], 'The deposit goes with its order');
    }

    public function test_a_deposit_in_another_currency_needs_the_orders_rate(): void
    {
        $usd = (int) DB::table('currencies')->where('code', 'USD')->value('id');
        $parent = DB::table('accounts')->find(DB::table('payment_methods')->where('id', $this->cash)->value('account_id'));
        $till = $this->create('account', ['company_id' => $this->company->id, 'account_name' => 'Dollar till', 'account_number' => '1899', 'parent_account_id' => $parent->parent_account_id, 'root_type' => $parent->root_type, 'account_type' => $parent->account_type, 'account_currency_id' => $usd])->id;
        $dollars = $this->create('payment_method', ['method_name' => 'Dollars', 'company_id' => $this->company->id, 'account_id' => $till])->id;
        $values = ['currency_id' => $usd, 'conversion_rate' => '1500', 'paid_now_amount' => '33.33'];
        $this->assertErrors(['paid_now_method_id' => 'Cash is in another currency than the order. Choose a method in the order\'s currency.'], fn () => $this->draft($values + ['paid_now_method_id' => $this->cash], ['rate' => '10']));

        $order = $this->submitted($values + ['paid_now_method_id' => $dollars], ['rate' => '10']);
        $invoice = $this->act($order, 'makeInvoice');
        $this->assertSame('33.330', (string) $invoice->deposit_amount);
        $other = $this->documents->update($invoice, ['conversion_rate' => '1480'], $this->admin);
        $this->assertSame('0.000', (string) $other->deposit_amount);
        $this->assertSame($order->name, $this->get("http://acme.zanix.test/next/d/sales_invoice/{$invoice->id}")->assertOk()->inertiaProps('screen.info.deposit.otherRate'));
        $invoice = $this->documents->submit($this->documents->update($other, ['conversion_rate' => '1500'], $this->admin), $this->admin)->refresh();
        $this->assertSame(['66.670', '0.000'], [(string) $invoice->outstanding_amount, bcsub($this->payment()->unallocated_amount, $this->payment()->advance_used, 3)]);
        $this->documents->cancel($invoice, $this->admin);
        $this->assertSame('0.000', $this->payment()->advance_used);
    }

    public function test_delivering_in_parts_then_invoicing_what_was_delivered(): void
    {
        $order = $this->submitted(['deliver_in' => 'In 3 days'], ['qty' => '10', 'free_qty' => '2']);
        $this->assertSame([['10.000000000', false], ['2.000000000', true]], $this->documents->rows($order, 'items')->map(fn ($r) => [(string) $r->qty, (bool) $r->is_given_free])->all());
        $this->assertEqualsCanonicalizing(['makeDeliveryNote', 'makeInvoice', 'changeOrder', 'closeOrder'], $this->steps($order));

        $note = $this->act($order, 'makeDeliveryNote');
        $rows = $this->documents->rows($note, 'items');
        $this->documents->submit($this->documents->update($note, ['items' => [['id' => $rows[0]->id, 'qty' => '4'], ['id' => $rows[1]->id, 'qty' => '1']]], $this->admin), $this->admin);

        $info = $this->get(self::APP.'/'.$order->id)->assertOk()->inertiaProps('screen.info');
        $this->assertSame('part', $info['state']);
        $this->assertSame([['percent' => 40, 'amount' => '4000.000', 'of' => '10000.000'], 0], [$info['order']['delivered'], $info['order']['invoiced']['percent']]);
        $this->assertSame([['qty' => '6', 'unit' => 'Piece']], $info['order']['left']);
        $this->assertSame([['qty' => '1', 'unit' => 'Piece']], $info['order']['leftFree']);
        $this->assertSame([['10', '4', '6'], ['qty' => '2', 'left' => '1', 'unit' => 'Piece']], [[$info['order']['rows'][0]['qty'], $info['order']['rows'][0]['delivered'], $info['order']['rows'][0]['left']], $info['order']['rows'][0]['free']]);
        $this->assertSame([3, null, [$note->name]], [$info['order']['days'], $info['order']['short'], array_column($info['order']['made'], 'name')]);
        $this->assertNotContains('changeOrder', $this->steps($order->refresh()));

        $invoice = $this->act($order, 'invoiceDelivered');
        $this->assertSame(['4000.000', false], [(string) $invoice->grand_total, (bool) $invoice->update_stock]);
        $this->assertSame([['4.000000000', true], ['1.000000000', true]], $this->documents->rows($invoice, 'items')->map(fn ($r) => [(string) $r->qty, $r->dn_detail_id !== null])->all());
        $this->documents->submit($invoice, $this->admin);
        $this->assertSame('Completed', DB::table('delivery_notes')->where('id', $note->id)->value('status'));
        $this->assertNotContains('invoiceDelivered', $this->steps($order->refresh()));

        // The rest, and then it is done.
        $this->documents->submit($this->act($order, 'makeDeliveryNote'), $this->admin);
        $this->assertSame('to_invoice', $this->get(self::APP.'/'.$order->id)->inertiaProps('screen.info.state'));
        $this->documents->submit($this->act($order->refresh(), 'invoiceDelivered'), $this->admin);
        $this->assertSame(['Completed', []], [$order->refresh()->status, $this->steps($order)]);
    }

    public function test_the_next_step_asks_where_the_goods_leave_from_only_when_nothing_says_it(): void
    {
        $this->assertSame([], $this->get(self::APP.'/'.$this->submitted()->id)->inertiaProps('screen.info.order.warehouses'));
        $this->create('warehouse', ['warehouse_name' => 'Shop', 'company_id' => $this->company->id]);
        $order = $this->submitted(['set_warehouse_id' => null], ['qty' => '100']);
        $info = $this->get(self::APP.'/'.$order->id)->assertOk()->inertiaProps('screen.info.order');
        $this->assertContains($this->warehouse, array_column($info['warehouses'], 'id'));
        $this->assertNull($info['short'], 'Counted in every warehouse');
        $this->assertSame('Sunflower oil', $this->get(self::APP.'/'.$this->submitted(['set_warehouse_id' => null], ['qty' => '101'])->id)->inertiaProps('screen.info.order.short'));
        $this->assertErrors(['data.warehouse' => 'Choose the warehouse the goods leave from.'], fn () => $this->act($order, 'makeDeliveryNote'));
        $note = $this->act($order, 'makeDeliveryNote', ['warehouse' => (string) $this->warehouse]);
        $this->assertSame($this->warehouse, (int) $this->documents->rows($note, 'items')->first()->warehouse_id);
    }

    public function test_closing_with_the_deposit_used_on_what_was_delivered(): void
    {
        $order = $this->withDeposit('3000');
        $this->deliver($order, '4');
        $this->assertErrors(['data.deposit' => 'Choose what happens to the deposit.'], fn () => $this->act($order->refresh(), 'closeOrder'));
        $this->act($order->refresh(), 'closeOrder', ['deposit' => 'Use', 'reason' => 'We cannot get the goods']);
        $this->assertSame(['Closed', 'We cannot get the goods', 'Use'], [$order->refresh()->status, $order->closed_reason, $order->closed_deposit]);
        $this->assertEqualsCanonicalizing(['invoiceDelivered', 'openAgain'], $this->steps($order));

        $invoice = $this->documents->submit($this->act($order, 'invoiceDelivered'), $this->admin)->refresh();
        $this->assertSame(['4000.000', '1000.000', 'Closed'], [(string) $invoice->grand_total, (string) $invoice->outstanding_amount, $order->refresh()->status]);

        // Nothing more of it leaves until it is opened again.
        $line = $this->documents->rows($order, 'items')->first();
        $late = $this->create('delivery_note', ['customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->warehouse, 'items' => [['item_id' => $this->oil, 'qty' => '1', 'so_detail_id' => $line->id]]]);
        $this->assertErrors(['items' => "Row 1: {$order->name} is closed, so nothing more of it is delivered. Open the order again first."], fn () => $this->documents->submit($late, $this->admin));
        $this->act($order, 'openAgain');
        $this->assertSame(['To Deliver and Bill', null, null], [$order->refresh()->status, $order->closed_reason, $order->closed_deposit]);
        $this->documents->submit($late->refresh(), $this->admin);
    }

    public function test_keeping_the_deposit_as_credit_or_giving_it_back(): void
    {
        $kept = $this->withDeposit('3000');
        $this->assertErrors(['data.deposit' => 'Nothing that was delivered is waiting for an invoice. Keep the deposit as credit, or give it back.'], fn () => $this->act($kept, 'closeOrder', ['deposit' => 'Use']));
        $this->deliver($kept, '4');
        $this->act($kept->refresh(), 'closeOrder', ['deposit' => 'Keep']);
        $invoice = $this->act($kept->refresh(), 'invoiceDelivered');
        $this->assertSame('0.000', (string) $invoice->deposit_amount, 'They keep it for something else');
        $this->assertSame('-3000.000', $this->owes());

        $back = $this->withDeposit('2000');
        $this->act($back, 'closeOrder', ['deposit' => 'Back', 'method' => (string) $this->cash]);
        $payment = DB::table('payment_entries')->where(['paid_with_id' => $back->id, 'paid_with_type' => 'sales_order', 'payment_type' => 'Receive'])->first();
        $refund = DB::table('payment_entries')->where('refund_of_id', $payment->id)->first();
        $this->assertSame(['Pay', '2000.000', 1, '2000.000', '-3000.000'], [$refund->payment_type, $refund->total_paid, $refund->docstatus, $payment->advance_used, $this->owes()]);
        $entries = DB::table('gl_entries')->where(['voucher_type' => 'payment_entry', 'voucher_id' => $refund->id])->get();
        $this->assertSame(['2000.000', '2000.000'], [(string) $entries->sum('debit') === '2000' ? '2000.000' : bcadd((string) $entries->sum('debit'), '0', 3), bcadd((string) $entries->sum('credit'), '0', 3)]);
        $this->get("http://acme.zanix.test/next/d/payment_entry/{$refund->id}")->assertOk();
        $this->get(route('zanix.print', ['subdomain' => 'acme', 'doctype' => 'payment_entry', 'id' => $refund->id]))->assertOk()->assertSee('Karwan Market');
        $info = $this->get(self::APP.'/'.$back->id)->assertOk()->inertiaProps('screen.info.order');
        $this->assertSame([$refund->name, 'Back'], [$info['deposit']['back']['name'], $info['closed']['deposit']]);

        $document = Document::for(DocType::named('payment_entry'))->newQuery();
        $this->assertErrors(['docstatus' => "This money was given back to the customer with {$refund->name}. Cancel that first."], fn () => $this->documents->cancel((clone $document)->find($payment->id), $this->admin));
        $this->documents->cancel((clone $document)->find($refund->id), $this->admin);
        $this->assertSame(['0.000', '-5000.000'], [DB::table('payment_entries')->where('id', $payment->id)->value('advance_used'), $this->owes()]);
    }

    public function test_giving_it_back_needs_a_manager(): void
    {
        $seller = $this->seller();
        $order = $this->withDeposit('2000');
        $this->admin->forceFill(['approval_pin' => Hash::make('4321')])->save();
        $this->flushSession();
        $this->actingAs($seller);
        $this->assertTrue($this->get(self::APP.'/'.$order->id)->assertOk()->inertiaProps('screen.info.order.asksPin'));
        $close = fn (array $more = []) => $this->act($order->refresh(), 'closeOrder', ['deposit' => 'Back', 'method' => (string) $this->cash] + $more, $seller);
        $this->assertErrors(['data.pin' => 'Type the manager PIN first.'], fn () => $close());
        $this->assertErrors(['data.pin' => 'That approval PIN doesn\'t belong to a manager. Check it and type it again.'], fn () => $close(['pin' => '9999']));
        $this->assertSame('To Deliver and Bill', $order->refresh()->status, 'Nothing is closed by halves');
        $close(['pin' => '4321']);
        $this->assertSame('Closed', $order->refresh()->status);

        // Without the right to cancel it can't be changed, and nobody sees links to what they may not read.
        $this->assertNotContains('changeOrder', $this->steps($this->submitted(), $seller));
        $this->assertNull($this->get(self::APP.'/'.$order->id)->inertiaProps('screen.info.order.deposit.url'));
    }

    public function test_changing_an_order_makes_a_new_draft_with_its_deposit(): void
    {
        $order = $this->withDeposit('2000');
        $draft = $this->act($order, 'changeOrder');
        $this->assertSame([2, 'Draft', $order->name.'-1', '0.000'], [$order->refresh()->docstatus->value, $draft->status, $draft->name, $this->owes()]);
        $this->documents->submit($draft, $this->admin);
        $this->assertSame('-2000.000', $this->owes());
        $this->assertSame([2, 1], DB::table('payment_entries')->orderBy('id')->pluck('docstatus')->all());
    }

    public function test_a_code_counts_once_over_the_orders_invoices(): void
    {
        $this->create('referral_code', ['code' => 'FRIEND2', 'company_id' => $this->company->id, 'discount_type' => 'Percentage', 'discount_value' => '2', 'reward_type' => 'None', 'source_type' => 'Campaign', 'source_name' => 'Friends']);
        $order = $this->submitted(['referral_code' => 'friend2', 'discount_amount' => '1000']);
        $this->assertSame(['180.000', '8820.000'], [(string) $order->referral_discount, (string) $order->grand_total]);
        $first = $this->documents->submit($this->part($order, '4'), $this->admin);
        $second = $this->act($order->refresh(), 'makeInvoice');
        $this->assertSame('8820.000', bcadd((string) $first->grand_total, (string) $second->grand_total, 3));
        $this->assertNull($second->referral_code);
    }

    /** An invoice of some of the order, straight from it. */
    private function part(Document $order, string $qty): Document
    {
        $draft = $this->act($order->refresh(), 'makeInvoice');
        $discount = $draft->discount_amount === null ? [] : ['discount_amount' => bcdiv(bcmul((string) $draft->discount_amount, $qty, 6), '10', 3)];

        return $this->documents->update($draft, $discount + ['items' => [['id' => $this->documents->rows($draft, 'items')->first()->id, 'qty' => $qty]]], $this->admin);
    }

    private function deliver(Document $order, string $qty): void
    {
        $note = $this->act($order->refresh(), 'makeDeliveryNote');
        $this->documents->submit($this->documents->update($note, ['items' => [['id' => $this->documents->rows($note, 'items')->first()->id, 'qty' => $qty]]], $this->admin), $this->admin);
    }

    private function withDeposit(string $amount): Document
    {
        return $this->submitted(['paid_now_method_id' => $this->cash, 'paid_now_amount' => $amount]);
    }

    /** The first order's deposit. */
    private function payment(): object
    {
        return DB::table('payment_entries')->where('paid_with_type', 'sales_order')->orderBy('id')->first();
    }

    private function owes(): string
    {
        $sum = DB::table('gl_entries')->where(['party_type' => 'customer', 'party_id' => $this->customer])->selectRaw('coalesce(sum(debit - credit), 0) as owes')->value('owes');

        return bcadd((string) $sum, '0', 3);
    }

    private function seller(): User
    {
        $role = app(RoleManager::class)->create('Seller');
        app(RoleManager::class)->setPermissions($role, collect(['sales_order', 'customer', 'item'])->mapWithKeys(fn ($t) => [DocType::named($t)->id => ['read', 'write', 'create', 'submit']])->all());
        app(RoleManager::class)->setControls($role, '10', false);
        $seller = app(UserManager::class)->create(['name' => 'Seller', 'email' => 'seller@acme.test', 'password' => 'secret-secret-1']);
        app(UserManager::class)->setRoles($seller, [$role->id]);

        return $seller->refresh();
    }

    private function draft(array $values = [], array $row = []): Document
    {
        return $this->create('sales_order', $values + ['customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->warehouse, 'items' => [$row + ['item_id' => $this->oil, 'qty' => '10']]]);
    }

    private function submitted(array $values = [], array $row = []): Document
    {
        return $this->documents->submit($this->draft($values, $row), $this->admin)->refresh();
    }

    private function act(Document $order, string $name, array $answers = [], ?User $user = null): Document
    {
        $actions = app(DocumentActions::class);
        $user ??= $this->admin;

        return $actions->run($actions->find($order->docType(), $order, $user, $name), $order, $user, $answers)[0];
    }

    /** @return list<string> */
    private function steps(Document $order, ?User $user = null): array
    {
        return array_column(app(DocumentActions::class)->available($order->docType(), $order, $user ?? $this->admin), 'name');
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
