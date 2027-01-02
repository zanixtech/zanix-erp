<?php

namespace Tests\Feature\Selling;

use App\Documents\DocumentSummary;
use App\Metadata\DocumentActions;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** The delivery note's own form design (Aga, 2027-01-02): its order, who delivers, who received it, and what came back. */
class DeliveryNoteScreenTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test/next/d/delivery_note';

    private DocumentService $documents;

    private int $customer;

    private int $oil;

    private int $warehouse;

    private int $van;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
        $this->oil = $this->item('OIL', 'Sunflower oil');
        $this->create('item_price', ['item_id' => $this->oil, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '1000']);
        $this->warehouse = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false])->value('id');
        $this->van = $this->create('warehouse', ['warehouse_name' => 'Van 1', 'company_id' => $this->company->id, 'is_van' => true, 'sales_rep' => 'Driver A'])->id;
        DB::table('companies')->where('id', $this->company->id)->update(['uses_delivery_notes' => true]);
        $this->receive($this->oil, '100');
    }

    public function test_an_order_is_found_and_starts_with_what_is_left(): void
    {
        $order = $this->order(['deliver_in' => 'In 3 days'], ['free_qty' => '2']);
        $draft = $this->create('sales_order', $this->start() + ['items' => [['item_id' => $this->oil, 'qty' => '1']]]);

        foreach ([$order->name, 'karwan', '7501234'] as $q) {
            $this->getJson(self::APP.'/orders?q='.urlencode($q))->assertOk()->assertExactJson([['id' => $order->id, 'name' => $order->name, 'customer' => 'Karwan Market', 'by' => now()->addDays(3)->toDateString()]]);
        }
        $this->getJson(self::APP.'/orders?q=nobody')->assertOk()->assertExactJson([]);
        $this->getJson(self::APP."/orders/{$draft->id}")->assertNotFound();

        $start = $this->getJson(self::APP."/orders/{$order->id}")->assertOk()->json();
        $this->assertSame([['10', false], ['2', true]], array_map(fn ($r) => [$r['qty'], $r['is_free_item']], $start['values']['items']));
        $this->assertSame(['10', '10', '2', '100'], [$start['order']['lines'][0]['ordered'], $start['order']['lines'][0]['left'], $start['order']['lines'][0]['free']['left'], $start['order']['lines'][0]['stock']]);

        $info = $this->postJson(self::APP.'/calculate', ['values' => ['posting_date' => now()->toDateString()] + $start['values']])->assertOk()->json('info');
        $this->assertSame(['draft', $order->id, $this->warehouse], [$info['state'], $info['order']['id'], $info['places'][0]['id']]);

        $page = $this->get(self::APP.'/new')->assertOk();
        $this->assertSame(['delivery_note', true, ['Van 1', 'Driver A']], [$page->inertiaProps('screen.name'), $page->inertiaProps('screen.findsOrders'), [$page->inertiaProps('screen.vans.0.name'), $page->inertiaProps('screen.vans.0.rep')]]);
        $this->getJson(self::APP.'/items?q=sunfl&values[company_id]='.$this->company->id)->assertOk()->assertJsonPath('0.id', $this->oil);
        $this->get(self::APP.'/my-form')->assertOk();
    }

    public function test_goods_of_an_order_keep_its_prices_and_their_share_of_its_discount(): void
    {
        $order = $this->order(['discount_amount' => '1000'], ['rate' => '900']);
        $line = $this->documents->rows($order, 'items')->first();
        $note = $this->create('delivery_note', $this->start() + ['items' => [['item_id' => $this->oil, 'qty' => '4', 'rate' => '5', 'so_detail_id' => $line->id]]]);
        $this->assertSame([$order->id, '3600.000', '3200.000'], [(int) $note->sales_order_id, (string) $note->total, (string) $note->grand_total], 'What is typed on the note is not the price');

        // The same when its quantity changes, and the rest gets the rest.
        $note = $this->quantities($note, ['6']);
        $this->assertSame('4800.000', (string) $note->grand_total);
        $this->documents->submit($note, $this->admin);
        $rest = $this->act($order->refresh(), 'makeDeliveryNote');
        $this->assertSame(['3200.000', null], [(string) $rest->grand_total, $rest->remarks]);

        $this->assertErrors(['sales_order_id' => 'None of these items come from the order. Choose the order again, or choose "No order".'],
            fn () => $this->create('delivery_note', $this->start() + ['sales_order_id' => $order->id, 'items' => [['item_id' => $this->oil, 'qty' => '1']]]));
        $this->assertThrows(fn () => $this->documents->submit($this->quantities($rest, ['5']), $this->admin), ValidationException::class);
    }

    public function test_one_note_may_hold_goods_of_several_orders(): void
    {
        $rows = collect([$this->order(), $this->order([], ['rate' => '800'])])->map(fn ($o) => ['item_id' => $this->oil, 'qty' => '2', 'so_detail_id' => $this->documents->rows($o, 'items')->first()->id])->all();
        $note = $this->create('delivery_note', $this->start() + ['items' => $rows]);
        $this->assertSame([null, '3600.000'], [$note->sales_order_id, (string) $note->grand_total]);
        $this->assertNull($this->get(self::APP.'/'.$note->id)->assertOk()->inertiaProps('screen.info.order'));
    }

    public function test_who_delivers_is_one_of_the_companys_vans(): void
    {
        $this->assertArrayHasKey('delivery_van_id', $this->errorsOf(fn () => $this->direct('1', ['delivery_van_id' => $this->warehouse])));
        $this->assertSame('to_collect', $this->info($this->sent($this->direct('1')))['state']);
        $info = $this->info($this->sent($this->direct('1', ['delivery_van_id' => $this->van])));
        $this->assertSame(['on_way', 'Van 1, Driver A'], [$info['state'], $info['sent']['van']]);
    }

    public function test_they_took_everything(): void
    {
        $note = $this->sent($this->direct('3'));
        $this->assertEqualsCanonicalizing(['received', 'makeInvoice'], $this->steps($note));
        $this->assertErrors(['data.name' => 'Type who received it first.'], fn () => $this->act($note, 'received', ['name' => '  ', 'took' => 'all']));
        $this->post(self::APP."/{$note->id}/actions/received", ['data' => ['name' => 'Rebin', 'took' => 'all']]);
        $note->refresh();
        $this->assertSame(['Rebin', now()->toDateString()], [$note->received_by, $note->received_on?->toDateString()]);
        $this->assertSame(['to_invoice', 'Rebin', '0'], [$this->info($note)['state'], $this->info($note)['sent']['receivedBy'], $this->info($note)['sent']['back']]);
        $this->assertSame(['makeInvoice'], $this->steps($note));
        $this->assertContains('To invoice', array_column(app(DocumentSummary::class)->for($note)['status'], 'label'));
        $this->assertSame('97.000000', $this->stock());

        $invoice = $this->sent($this->act($note, 'makeInvoice'));
        $info = $this->info($note->refresh());
        $this->assertSame(['invoiced', [$invoice->name], false], [$info['state'], array_column($info['sent']['invoices'], 'name'), $info['sent']['invoices'][0]['draft']]);
        $this->assertSame([], $this->steps($note));
    }

    public function test_what_they_did_not_take_goes_back_stays_on_the_order_and_is_not_invoiced(): void
    {
        $order = $this->order(['discount_amount' => '1000'], ['free_qty' => '2']);
        $note = $this->sent($this->act($order, 'makeDeliveryNote'));
        [$goods, $free] = $this->documents->rows($note, 'items')->modelKeys();
        $take = fn (array $back) => fn () => $this->act($note, 'received', ['name' => 'Rebin', 'took' => 'part', 'back' => json_encode($back)]);

        $this->assertErrors(['data.back' => 'Type how many came back.'], $take([]));
        $this->assertErrors(['data.back' => 'Type how many came back of Sunflower oil as a number.'], $take([$goods => ['qty' => '-1']]));
        $this->assertErrors(['data.back' => 'Only 10 of Sunflower oil went out.'], $take([$goods => ['qty' => '11']]));
        $this->assertErrors(['data.back' => 'Everything came back, so cancel this delivery instead. The goods go back to stock and stay to be delivered.'], $take([$goods => ['qty' => '10'], $free => ['qty' => '2']]));
        $this->assertNull($note->refresh()->received_on, 'Nothing is confirmed by a wrong answer');
        $this->assertSame('88.000000', $this->stock());

        $take([$goods => ['qty' => '4'], $free => ['qty' => '1']])();
        $this->assertSame('93.000000', $this->stock());
        $this->assertSame('4200.000', $this->cost($note), '7 pieces at 600');
        $info = $this->info($note->refresh());
        $this->assertSame(['to_invoice', '4', '1', '5400'], [$info['state'], $info['sent']['back'], $info['sent']['backFree'], $info['sent']['total']]);
        $this->assertSame(['4', '1'], [$info['order']['lines'][0]['left'], $info['order']['lines'][0]['free']['left']]);
        $this->assertSame('To Deliver and Bill', $order->refresh()->status);

        // The invoice is only for what they took, with its share of the discount.
        $invoice = $this->sent($this->act($note, 'makeInvoice'));
        $this->assertSame(['5400.000', ['6.000000000', '1.000000000']], [(string) $invoice->grand_total, $this->documents->rows($invoice, 'items')->map(fn ($r) => (string) $r->qty)->all()]);
        $this->assertSame('Completed', $note->refresh()->status);

        // The rest of the order, and then it is done.
        $rest = $this->sent($this->act($order->refresh(), 'makeDeliveryNote'));
        $this->assertSame(['4.000000000', '1.000000000'], $this->documents->rows($rest, 'items')->map(fn ($r) => (string) $r->qty)->all());
        $last = $this->sent($this->act($rest, 'makeInvoice'));
        $this->assertSame(['3600.000', 'Completed', '88.000000'], [(string) $last->grand_total, $order->refresh()->status, $this->stock()]);

        // Cancelling puts back only what stayed away.
        $this->documents->cancel($invoice, $this->admin);
        $this->documents->cancel($note->refresh(), $this->admin);
        $this->assertSame(['95.000000', '0.000'], [$this->stock(), $this->cost($note)]);
        $this->assertSame('5.000000', bcadd((string) $this->documents->rows($order, 'items')->sum('delivered_qty'), '0', 6));
    }

    public function test_a_cost_corrected_later_also_corrects_what_came_back(): void
    {
        $note = $this->sent($this->direct('10'));
        $row = $this->documents->rows($note, 'items')->first()->id;
        $this->act($note, 'received', ['name' => 'Rebin', 'took' => 'part', 'back' => json_encode([$row => ['qty' => '4']])]);
        $this->assertSame('3600.000', $this->cost($note));
        $this->receive($this->oil, '100', '800', 8);
        $this->assertSame('4800.000', $this->cost($note), '6 pieces at 800: the first ones in go out first');
        $this->assertSame(0, bccomp((string) DB::table('stock_ledger_entries')->where(['item_id' => $this->oil, 'is_cancelled' => false])->sum('stock_value_difference'), (string) (200 * 700 - 4800), 3));
    }

    public function test_a_part_of_a_set_that_came_back_brings_its_items_back(): void
    {
        $soap = $this->item('SOAP', 'Soap');
        $this->receive($soap, '100', '200');
        $set = (int) $this->create('product_bundle', ['bundle_name' => 'Kitchen set', 'items' => [['item_id' => $this->oil, 'qty' => '1'], ['item_id' => $soap, 'qty' => '2']]])->item_id;
        $order = $this->sent($this->create('sales_order', $this->start() + ['items' => [['item_id' => $set, 'qty' => '5', 'rate' => '2000']]]));
        $start = $this->getJson(self::APP."/orders/{$order->id}")->assertOk()->json('order.lines.0');
        $this->assertSame([true, '5', '50'], [$start['goods'], $start['left'], $start['stock']], 'As many sets as their items make');

        $note = $this->sent($this->act($order, 'makeDeliveryNote'));
        $this->assertSame('5000.000', $this->cost($note));
        $this->act($note, 'received', ['name' => 'Rebin', 'took' => 'part', 'back' => json_encode([$this->documents->rows($note, 'items')->first()->id => ['qty' => '2']])]);
        $of = fn (int $item) => (int) DB::table('stock_ledger_entries')->where(['item_id' => $item, 'is_cancelled' => false])->sum('actual_qty');
        $this->assertSame([97, 94, '3000.000'], [$of($this->oil), $of($soap), $this->cost($note)]);
        // Both items' costs corrected later: each part of the set by its own.
        $this->receive($soap, '100', '300', 8);
        $this->assertSame('3600.000', $this->cost($note));
        $this->documents->cancel($note->refresh(), $this->admin);
        $this->assertSame([100, 200, '0.000'], [$of($this->oil), $of($soap), $this->cost($note)]);
    }

    public function test_serial_numbers_that_came_back_can_be_sold_again(): void
    {
        $phone = $this->item('PHONE', 'Phone', ['has_serial_no' => true]);
        $this->documents->submit($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays(5)->toDateString(),
            'items' => [['item_id' => $phone, 'qty' => '3', 't_warehouse_id' => $this->warehouse, 'basic_rate' => '600', 'serial_nos' => "A1\nA2\nA3"]]]), $this->admin);
        $note = $this->sent($this->create('delivery_note', $this->start() + ['items' => [['item_id' => $phone, 'qty' => '2', 'rate' => '900', 'serial_nos' => "A1\nA2"]]]));
        $row = $this->documents->rows($note, 'items')->first()->id;
        $take = fn (string $serials) => fn () => $this->act($note, 'received', ['name' => 'Rebin', 'took' => 'part', 'back' => json_encode([$row => ['qty' => '1', 'serials' => $serials]])]);
        $this->assertErrors(['data.back' => 'Choose the serial numbers of Phone that came back.'], $take(''));
        $this->assertErrors(['data.back' => 'The serial number A3 of Phone did not go out with this delivery.'], $take('A3'));
        $take('A2')();
        $this->assertSame([['A1', 'A2'], ['A2']], [$this->info($note->refresh())['sent']['rows'][0]['serials'], $this->info($note)['sent']['rows'][0]['backSerials']]);
        $invoice = $this->sent($this->act($note, 'makeInvoice'));
        $this->assertSame('A1', trim((string) $this->documents->rows($invoice, 'items')->first()->serial_nos));

        $again = $this->sent($this->create('delivery_note', $this->start() + ['items' => [['item_id' => $phone, 'qty' => '1', 'rate' => '900', 'serial_nos' => 'A2']]]));
        $this->assertSame(1, $again->docstatus->value);
    }

    public function test_an_order_invoiced_ahead_leaves_nothing_to_invoice(): void
    {
        $order = $this->order();
        $this->sent($this->act($order, 'makeInvoice'));
        $note = $this->sent($this->act($order->refresh(), 'makeDeliveryNote'));
        $this->assertSame(['invoiced', ['received']], [$this->info($note)['state'], $this->steps($note)], 'Who received it can still be said');
    }

    public function test_after_an_invoice_goods_come_back_on_a_sales_return(): void
    {
        $note = $this->sent($this->direct('3'));
        $this->sent($this->act($note, 'makeInvoice'));
        $row = $this->documents->rows($note, 'items')->first()->id;
        $this->assertErrors(['data.back' => 'This delivery is already invoiced, so use a sales return for what came back.'],
            fn () => $this->act($note->refresh(), 'received', ['name' => 'Rebin', 'took' => 'part', 'back' => json_encode([$row => ['qty' => '1']])]));
        $this->act($note, 'received', ['name' => 'Rebin', 'took' => 'all']);
        $this->assertSame('Rebin', $note->refresh()->received_by);
    }

    public function test_the_print_says_who_received_it_and_what_came_back(): void
    {
        $order = $this->order();
        $note = $this->sent($this->documents->update($this->act($order, 'makeDeliveryNote'), ['delivery_van_id' => $this->van], $this->admin));
        $url = route('zanix.print', ['doctype' => 'delivery_note', 'id' => $note->id], false);
        $this->get('http://acme.zanix.test'.$url)->assertOk()->assertSee($order->name)->assertSee('Van 1')->assertDontSee('Came back')->assertDontSee('Total without what came back');
        $row = $this->documents->rows($note, 'items')->first()->id;
        $this->act($note, 'received', ['name' => 'Rebin', 'took' => 'part', 'back' => json_encode([$row => ['qty' => '4']])]);
        $this->get('http://acme.zanix.test'.$url)->assertOk()->assertSee('Rebin')->assertSee('Came back: 4')->assertSee('Total without what came back')->assertSee('6,000');
    }

    public function test_who_may_do_what(): void
    {
        $note = $this->sent($this->direct('3'));
        $order = $this->order();
        $made = $this->act($order, 'makeDeliveryNote');
        $role = app(RoleManager::class)->create('Driver');
        app(RoleManager::class)->setPermissions($role, [DocType::named('delivery_note')->id => ['read', 'create']]);
        $driver = app(UserManager::class)->create(['name' => 'Driver', 'email' => 'driver@acme.test', 'password' => 'secret-secret-1']);
        app(UserManager::class)->setRoles($driver, [$role->id]);
        $driver->refresh();
        $this->assertSame([], $this->steps($note, $driver));
        $this->flushSession();
        $this->actingAs($driver);
        $page = $this->get(self::APP.'/'.$note->id)->assertOk();
        $this->assertSame([false, null], [$page->inertiaProps('screen.findsOrders'), $page->inertiaProps('screen.info.entries')]);
        $this->getJson(self::APP.'/orders?q=karwan')->assertOk()->assertExactJson([]);
        $this->getJson(self::APP."/orders/{$order->id}")->assertNotFound();
        $this->assertNull($this->postJson(self::APP.'/calculate', ['values' => ['sales_order_id' => $order->id] + $this->start() + ['items' => []]])->assertOk()->json('info.order'));

        // The note made from an order shows that order's lines, or they couldn't change how many go out.
        $this->assertSame($order->name, $this->get(self::APP.'/'.$made->id)->assertOk()->inertiaProps('screen.info.order.name'));
    }

    private function start(): array
    {
        return ['customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->warehouse];
    }

    private function order(array $values = [], array $row = []): Document
    {
        return $this->sent($this->create('sales_order', $values + $this->start() + ['items' => [$row + ['item_id' => $this->oil, 'qty' => '10']]]));
    }

    private function direct(string $qty, array $values = []): Document
    {
        return $this->create('delivery_note', $values + $this->start() + ['items' => [['item_id' => $this->oil, 'qty' => $qty]]]);
    }

    private function sent(Document $document): Document
    {
        return $this->documents->submit($document, $this->admin)->refresh();
    }

    /** @param  list<string>  $quantities */
    private function quantities(Document $note, array $quantities): Document
    {
        $ids = $this->documents->rows($note, 'items')->modelKeys();

        return $this->documents->update($note, ['items' => array_map(fn ($qty, $i) => ['id' => $ids[$i], 'qty' => $qty], $quantities, array_keys($quantities))], $this->admin);
    }

    private function info(Document $note): array
    {
        return $this->get(self::APP.'/'.$note->id)->assertOk()->inertiaProps('screen.info');
    }

    private function stock(): string
    {
        return bcadd((string) DB::table('stock_ledger_entries')->where(['item_id' => $this->oil, 'warehouse_id' => $this->warehouse, 'is_cancelled' => false])->sum('actual_qty'), '0', 6);
    }

    /** What the books say the note's goods cost. */
    private function cost(Document $note): string
    {
        return bcadd((string) DB::table('gl_entries')->where(['voucher_type' => 'delivery_note', 'voucher_id' => $note->id, 'account_id' => $this->company->refresh()->default_cogs_account_id, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit - credit), 0) as v')->value('v'), '0', 3);
    }

    private function receive(int $item, string $qty, string $rate = '600', int $daysAgo = 5): void
    {
        $this->sent($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays($daysAgo)->toDateString(),
            'items' => [['item_id' => $item, 'qty' => $qty, 't_warehouse_id' => $this->warehouse, 'basic_rate' => $rate]]]));
    }

    private function item(string $code, string $name, array $more = []): int
    {
        return $this->create('item', $more + ['name' => $code, 'item_name' => $name, 'is_stock_item' => true, 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id')])->id;
    }

    private function act(Document $document, string $name, array $answers = []): Document
    {
        $actions = app(DocumentActions::class);

        return $actions->run($actions->find($document->docType(), $document, $this->admin, $name), $document, $this->admin, $answers)[0];
    }

    /** @return list<string> */
    private function steps(Document $document, ?User $user = null): array
    {
        return array_column(app(DocumentActions::class)->available($document->docType(), $document, $user ?? $this->admin), 'name');
    }

    private function errorsOf(callable $write): array
    {
        try {
            $write();
        } catch (ValidationException $e) {
            return array_map(fn ($m) => $m[0], $e->errors());
        }

        return [];
    }

    private function assertErrors(array $expected, callable $write): void
    {
        $errors = $this->errorsOf($write);
        $this->assertSame($expected, array_intersect_key($errors, $expected), json_encode($errors));
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }
}
