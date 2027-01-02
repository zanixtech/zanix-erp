<?php

namespace Tests\Feature\Selling;

use App\Documents\DocumentSummary;
use App\Inventory\DamagedGoods;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\Credits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sales return's own form design (Aga, 2027-01-02) and the rules that came with it. */
class SalesReturnScreenTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test/next/d/sales_return';

    private DocumentService $documents;

    private int $customer;

    private int $oil;

    private int $main;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->create('customer', ['name' => 'C-K', 'customer_name' => 'Karwan Market', 'phone' => '07501234567',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
        $this->oil = $this->item('OIL', 'Sunflower oil', '2500');
        $this->main = (int) DB::table('warehouses')->where(['company_id' => $this->company->id, 'is_group' => false, 'is_transit' => false])->orderBy('id')->value('id');
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $this->stock($this->oil, '100', '2000');
    }

    public function test_money_back_first_gives_back_what_was_paid_and_the_rest_lowers_the_debt(): void
    {
        $invoice = $this->sale(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '10000']); // 20 for 50,000
        $line = $this->line($invoice);
        $return = $this->back($invoice, [[$line, '8']], ['refund_mode' => 'Refund', 'payment_method_id' => $this->cash, 'cash_first' => true]); // 20,000

        $this->assertSame(['10000.000', '10000.000', '30000.000'], [(string) $return->refunded_amount, (string) $return->applied_to_invoice, (string) $invoice->refresh()->outstanding_amount]);
        $this->assertSame('10000.000', $this->posted($return, $this->cashAccount(), 'credit'));

        // Everything paid is given back already: a second refund finds no money left and lowers the debt.
        $second = $this->back($invoice, [[$line, '2']], ['refund_mode' => 'Refund', 'payment_method_id' => $this->cash, 'cash_first' => true]);
        $this->assertSame(['0.000', '5000.000'], [(string) $second->refunded_amount, (string) $second->applied_to_invoice]);

        $this->documents->cancel($second, $this->admin);
        $this->documents->cancel($return->refresh(), $this->admin);
        $this->assertSame('40000.000', (string) $invoice->refresh()->outstanding_amount);
        $this->assertSame('0.000000', (string) DB::table('sales_invoice_items')->where('id', $line)->value('returned_qty'));
    }

    public function test_the_debt_first_pays_back_only_what_is_over(): void
    {
        $invoice = $this->sale(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '40000']);
        $return = $this->back($invoice, [[$this->line($invoice), '8']], ['refund_mode' => 'Refund', 'payment_method_id' => $this->cash]);

        $this->assertSame(['10000.000', '10000.000', '0.000'], [(string) $return->refunded_amount, (string) $return->applied_to_invoice, (string) $invoice->refresh()->outstanding_amount]);
    }

    public function test_credit_from_a_paid_invoice_can_pay_another(): void
    {
        $invoice = $this->sale(['paid_now_method_id' => $this->cash]);
        $return = $this->back($invoice, [[$this->line($invoice), '8']]);
        $this->assertSame(['0.000', '0.000'], [(string) $return->refunded_amount, (string) $return->applied_to_invoice]);

        $other = $this->sale();
        $this->assertSame('20000.000', bcadd((string) collect(app(Credits::class)->available('sales_invoice', (object) $other->getAttributes()))->sum(fn ($source) => (float) $source[4]), '0', 3));
    }

    public function test_free_goods_come_back_free_or_are_kept_and_paid_for(): void
    {
        $invoice = $this->sale([], ['free_qty' => '4']);
        [$paid, $free] = [$this->line($invoice), $this->line($invoice, true)];

        $return = $this->back($invoice, [[$paid, '5'], [$free, '1']]);
        $this->assertSame('12500.000', (string) $return->grand_total);
        $this->assertSame([false, true], $this->documents->rows($return, 'items')->map(fn ($r) => (bool) $r->is_free_item)->all());
        $this->assertSame('82.000000', $this->inStock($this->main), '100 less 24, and 6 came back');

        $kept = $this->back($invoice, [[$paid, '10'], [$free, '2', ['is_kept' => true]]]);
        $this->assertSame('20000.000', (string) $kept->grand_total, '25,000 less 2 at 2,500');
        $this->assertSame('92.000000', $this->inStock($this->main), 'The kept ones stay with the customer');
        $sales = (int) DB::table('sales_invoice_items')->where('id', $paid)->value('income_account_id');
        $this->assertSame(['25000.000', '5000.000'], [$this->posted($kept, $sales, 'debit'), $this->posted($kept, $sales, 'credit')]);
        $amounts = collect(app(DocumentSummary::class)->for($kept, $this->admin)['amounts'])->pluck('value', 'label');
        $this->assertSame(['IQD 25,000', '−IQD 5,000', 'IQD 20,000'], [$amounts['Goods that came back'], $amounts['Free ones they keep'], $amounts['Total']]);

        // One of the four is left: paid for ones can't come back as free ones.
        $this->assertErrors('items.1.qty', 'Row 2: only 1 can still be returned (4 on the invoice).', fn () => $this->draft($invoice, [[$paid, '1'], [$free, '2']]));
        $this->assertErrors('items.0.item_id', 'Row 1: only goods the invoice gave free can be kept and paid for.', fn () => $this->draft($invoice, [[$paid, '1', ['is_kept' => true]]]));
        $this->assertErrors('items', null, fn () => $this->draft($invoice, [[$free, '1', ['is_kept' => true]]]), 'Nothing came back to take it off');
    }

    public function test_damaged_goods_are_kept_apart_and_not_sold(): void
    {
        $this->assertNull(DamagedGoods::find($this->company->id));
        $invoice = $this->sale();
        $line = $this->line($invoice);
        $mixed = $this->back($invoice, [[$line, '5', ['damaged_qty' => '2']]], ['goods_condition' => 'Some damaged']);

        $damaged = DamagedGoods::find($this->company->id);
        $this->assertSame(['83.000000', '2.000000'], [$this->inStock($this->main), $this->inStock($damaged)]);
        $this->back($invoice, [[$line, '3']], ['goods_condition' => 'Damaged']);
        $this->assertSame(['83.000000', '5.000000', 1], [$this->inStock($this->main), $this->inStock($damaged), DB::table('warehouses')->where('is_damaged', true)->count()]);
        $this->back($invoice, [[$line, '1']], ['update_stock' => false, 'goods_condition' => 'Damaged']);
        $this->assertSame('5.000000', $this->inStock($damaged), 'Goods that are not with us move no stock');

        $this->documents->cancel($mixed->refresh(), $this->admin);
        $this->assertSame(['80.000000', '3.000000'], [$this->inStock($this->main), $this->inStock($damaged)]);

        $name = DB::table('warehouses')->where('id', $damaged)->value('warehouse_name');
        $this->assertErrors('items.0.warehouse_id', "Row 1: {$name} keeps damaged goods, so nothing is sold from it. Choose another warehouse.", fn () => $this->sale(['set_warehouse_id' => $damaged]));
        $this->assertErrors('items.0.damaged_qty', 'Row 1: only 2 came back, so no more than that can be damaged.', fn () => $this->draft($invoice, [[$line, '2', ['damaged_qty' => '3']]], ['goods_condition' => 'Some damaged']));
    }

    public function test_an_approval_is_for_the_return_the_manager_saw(): void
    {
        $cashier = $this->cashier();
        $invoice = $this->sale(['paid_now_method_id' => $this->cash]);
        $line = $this->line($invoice);
        $values = ['refund_mode' => 'Refund', 'payment_method_id' => $this->cash, 'cash_first' => true];
        $draft = $this->draft($invoice, [[$line, '2']], $values, $cashier);
        $this->actingAs($cashier);
        $this->assertErrors('approval_pin', null, fn () => $this->documents->submit($draft->refresh(), $cashier));

        $info = $this->info($this->values($invoice, [[$line, '2']], $values));
        $this->assertSame(['A refund of 5,000 is paid back.'], $info['approval']['reasons']);
        $draft = $this->documents->update($draft->refresh(), ['approval_pin' => '4321'], $cashier);
        $this->assertSame(['Manager Hawre', $info['approval']['key']], [$draft->approved_by, $draft->approved_for], 'What was worked out before saving is what is saved');

        $this->assertSame('Manager Hawre', $this->documents->update($draft->refresh(), ['remarks' => 'Wet boxes', 'goods_condition' => 'Damaged'], $cashier)->approved_by);
        $row = ['id' => $this->documents->rows($draft, 'items')->first()->id, 'invoice_detail_id' => $line, 'item_id' => $this->oil, 'qty' => '9'];
        $this->assertNull($this->documents->update($draft->refresh(), ['items' => [$row]], $cashier)->approved_by);
    }

    public function test_the_form_shows_the_sale_and_each_way_the_money_can_go(): void
    {
        $invoice = $this->sale(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '10000'], ['free_qty' => '4', 'discount_percentage' => '10']); // 45,000
        $line = $this->line($invoice);
        $info = $this->info($this->values($invoice, [[$line, '8']], ['refund_mode' => 'Refund', 'cash_first' => true, 'payment_method_id' => $this->cash]));

        $this->assertSame(['45000', '10000', '35000', 'Karwan Market'], [$info['invoice']['total'], $info['invoice']['paid'], $info['invoice']['left'], $info['invoice']['customer']]);
        $sold = $info['invoice']['lines'][0];
        $this->assertSame([1, '20', '20', '2250', '2500'], [count($info['invoice']['lines']), $sold['sold'], $sold['left'], $sold['price'], $sold['list']]);
        $this->assertSame(['4', '2250'], [$sold['free']['sold'], $sold['free']['charge']], 'Kept ones cost what they paid for the same item');
        $this->assertSame(['10000', '8000', '27000'], [$info['money']['refunded'], $info['money']['applied'], $info['money']['after']]);
        $this->assertSame(['cash' => ['applied' => '8000', 'refunded' => '10000'], 'debt' => ['applied' => '18000', 'refunded' => '0']], $info['money']['orders']);
        $this->assertSame($this->main, $info['rows'][0]['warehouse']['id'], 'Back to where it was sold from');
    }

    public function test_the_entries_shown_are_the_ones_posted(): void
    {
        $invoice = $this->sale(['paid_now_method_id' => $this->cash, 'paid_now_amount' => '10000'], ['free_qty' => '4']);
        $rows = [[$this->line($invoice), '8', ['damaged_qty' => '3']], [$this->line($invoice, true), '2', ['is_kept' => true]]];
        $extra = ['refund_mode' => 'Refund', 'cash_first' => true, 'payment_method_id' => $this->cash, 'goods_condition' => 'Some damaged'];
        $shown = $this->info($this->values($invoice, $rows, $extra))['entries'];
        $return = $this->back($invoice, $rows, $extra);

        $posted = $this->get(self::APP.'/'.$return->id)->assertOk()->inertiaProps('screen.info.entries');
        $this->assertSame([false, true], [$shown['posted'], $posted['posted']]);
        $this->assertEqualsCanonicalizing($posted['rows'], $shown['rows']);
        $this->assertNotEmpty($shown['rows']);
    }

    public function test_without_a_receipt_the_walk_in_customer_and_todays_price(): void
    {
        $values = ['company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'without_receipt' => true, 'refund_mode' => 'Refund', 'payment_method_id' => $this->cash,
            'update_stock' => true, 'set_warehouse_id' => $this->main, 'items' => [['item_id' => $this->oil, 'qty' => '2']]];
        $this->assertErrors('customer_id', null, fn () => $this->create('sales_return', $values), 'Nobody to record it for');

        $walkIn = $this->create('customer', ['name' => 'WALK', 'customer_name' => 'Walk-in', 'phone' => self::uniquePhone(), 'customer_group_id' => DB::table('customer_groups')->where('is_group', false)->value('id')])->id;
        DB::table('customers')->where('id', $walkIn)->update(['is_walk_in' => true]);
        $info = $this->info($values);
        $this->assertSame(['Walk-in', null, '5000', '5000'], [$info['walkIn'], $info['invoice'], $info['totals']['total'], $info['money']['refunded']]);
        $this->assertContains('The customer has no receipt.', $info['approval']['reasons'], 'A manager too');

        $this->admin->forceFill(['approval_pin' => Hash::make('9876')])->save();
        $return = $this->documents->submit($this->create('sales_return', $values + ['approval_pin' => '9876']), $this->admin)->refresh();
        $this->assertSame([$walkIn, '5000.000', '102.000000'], [(int) $return->customer_id, (string) $return->refunded_amount, $this->inStock($this->main)]);
    }

    public function test_invoices_are_found_by_number_and_customer(): void
    {
        $first = $this->sale();
        $service = $this->create('item', ['name' => 'SRV', 'item_name' => 'Delivery', 'is_stock_item' => false, 'item_group_id' => DB::table('item_groups')->where('is_group', false)->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')])->id;
        $second = $this->sale(['update_stock' => false], ['item_id' => $service, 'rate' => '1000']);
        $this->documents->create(DocType::named('sales_invoice'), $this->saleValues(), $this->admin); // a draft
        $this->back($first, [[$this->line($first), '20']]);
        $find = fn (string $q) => $this->getJson(self::APP.'/invoices?q='.urlencode($q))->assertOk()->json();

        $this->assertSame([$second->id, $first->id], array_column($find('karwan'), 'id'), 'Submitted ones, the newest first');
        $this->assertSame([[true, false], [false, true]], [array_column($find('karwan'), 'open'), array_column($find('karwan'), 'stock')]);
        $this->assertSame($first->name, $find(strtolower($first->name))[0]['name']);
        $this->assertSame([], $find(''));
        $this->assertSame('OIL', DB::table('items')->where('id', $this->getJson(self::APP.'/items?'.http_build_query(['q' => 'sunflower', 'values' => ['company_id' => $this->company->id]]))->assertOk()->json('0.id'))->value('name'));

        $this->flushSession();
        $this->actingAs($this->person('Nobody', []));
        $this->getJson(self::APP.'/invoices?q=karwan')->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->person('Returns only', ['sales_return' => ['read', 'write', 'create']]));
        $this->assertSame([], $find('karwan'), 'Invoices only for those who may see them');
    }

    public function test_the_make_return_button_opens_the_design(): void
    {
        $invoice = $this->sale([], ['free_qty' => '4']);
        $draft = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $page = $this->get(self::APP.'/'.$draft->id)->assertOk();

        $this->assertSame(['sales_return', $invoice->name], [$page->inertiaProps('screen.name'), $page->inertiaProps('screen.info.invoice.name')]);
        $this->assertSame([[20.0, false], [4.0, true]], array_map(fn ($r) => [(float) $r['qty'], (bool) $r['is_free_item']], $page->inertiaProps('values.items')));
        $this->get(self::APP.'/new')->assertOk();
        $this->assertNull($this->get('http://acme.zanix.test/next/d/purchase_return/new')->inertiaProps('screen'));
    }

    // ----

    private function saleValues(array $extra = [], array $row = []): array
    {
        return $extra + ['company_id' => $this->company->id, 'customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'update_stock' => true, 'set_warehouse_id' => $this->main,
            'items' => [$row + ['item_id' => $this->oil, 'qty' => '20']]];
    }

    private function sale(array $extra = [], array $row = []): Document
    {
        return $this->documents->submit($this->create('sales_invoice', $this->saleValues($extra, $row)), $this->admin)->refresh();
    }

    private function line(Document $invoice, bool $free = false): int
    {
        return (int) DB::table('sales_invoice_items')->where(['parent_id' => $invoice->id, 'parent_type' => 'sales_invoice', 'is_free_item' => $free])->value('id');
    }

    /** @param list<array{0: int, 1: string, 2?: array<string, mixed>}> $rows invoice line, quantity, more */
    private function values(Document $invoice, array $rows, array $extra = []): array
    {
        return $extra + ['company_id' => $this->company->id, 'customer_id' => $this->customer, 'return_against_id' => $invoice->id, 'posting_date' => now()->toDateString(), 'refund_mode' => 'Credit on account',
            'update_stock' => true, 'goods_condition' => 'Good', 'items' => array_map(fn ($r) => ['invoice_detail_id' => $r[0], 'item_id' => $this->oil, 'qty' => $r[1]] + ($r[2] ?? []), $rows)];
    }

    private function draft(Document $invoice, array $rows, array $extra = [], ?User $user = null): Document
    {
        return $this->documents->create(DocType::named('sales_return'), $this->values($invoice, $rows, $extra), $user ?? $this->admin);
    }

    private function back(Document $invoice, array $rows, array $extra = []): Document
    {
        return $this->documents->submit($this->draft($invoice, $rows, $extra), $this->admin)->refresh();
    }

    private function info(array $values): array
    {
        return $this->postJson(self::APP.'/calculate', ['values' => $values])->assertOk()->json('info');
    }

    private function inStock(int $warehouse): string
    {
        return (string) DB::table('bins')->where(['item_id' => $this->oil, 'warehouse_id' => $warehouse])->value('actual_qty');
    }

    private function cashAccount(): int
    {
        return (int) DB::table('payment_methods')->where('id', $this->cash)->value('account_id');
    }

    private function posted(Document $return, int $account, string $side): string
    {
        return (string) DB::table('gl_entries')->where(['voucher_type' => 'sales_return', 'voucher_id' => $return->id, 'account_id' => $account, 'is_cancelled' => false])->sum($side);
    }

    private function item(string $code, string $name, string $price): int
    {
        $id = $this->create('item', ['name' => $code, 'item_name' => $name, 'is_stock_item' => true, 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id')])->id;
        $this->create('item_price', ['item_id' => $id, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => $price]);

        return $id;
    }

    private function stock(int $item, string $qty, string $rate): void
    {
        $this->documents->submit($this->create('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDays(20)->toDateString(),
            'items' => [['item_id' => $item, 'qty' => $qty, 't_warehouse_id' => $this->main, 'basic_rate' => $rate]]]), $this->admin);
    }

    private function create(string $docType, array $values): Document
    {
        return $this->documents->create(DocType::named($docType), $values, $this->admin);
    }

    private function cashier(): User
    {
        $may = ['sales_invoice' => ['read'], 'sales_return' => ['read', 'write', 'create', 'submit'], 'customer' => ['read'], 'item' => ['read']];
        $this->person('Manager Hawre', $may, approves: true)->forceFill(['approval_pin' => Hash::make('4321')])->save();

        return $this->person('Cashier', $may);
    }

    /** @param array<string, list<string>> $may */
    private function person(string $name, array $may, bool $approves = false): User
    {
        $role = app(RoleManager::class)->create('Role of '.$name);
        app(RoleManager::class)->setPermissions($role, collect($may)->mapWithKeys(fn ($p, $type) => [DocType::named($type)->id => $p])->all());
        app(RoleManager::class)->setControls($role, null, $approves);
        $user = app(UserManager::class)->create(['name' => $name, 'email' => uniqid().'@acme.test', 'password' => 'secret-secret-1']);
        app(UserManager::class)->setRoles($user, [$role->id]);

        return $user;
    }

    private function assertErrors(string $field, ?string $message, callable $write, string $why = ''): void
    {
        try {
            $write();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), $why);
            $message === null || $this->assertSame($message, $e->errors()[$field][0]);

            return;
        }
        $this->fail('It was accepted. '.$why);
    }
}
