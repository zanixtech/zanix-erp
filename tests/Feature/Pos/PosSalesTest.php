<?php

namespace Tests\Feature\Pos;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Metadata\MetadataTestCase;

class PosSalesTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test/pos-api';

    private DocumentService $documents;

    private Document $profile;

    private Document $shift;

    private int $cash;

    private int $fib;

    private int $fan;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $wallet = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1117', 'account_name' => 'FIB Wallet',
            'parent_account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1110'])->value('parent_account_id'), 'root_type' => 'Asset', 'account_type' => 'Bank']);
        $this->fib = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'FIB', 'company_id' => $this->company->id, 'account_id' => $wallet->id], $this->admin)->id;
        $walkIn = $this->documents->create(DocType::named('customer'), ['name' => 'WALK-IN', 'is_walk_in' => true, 'customer_name' => 'Walk-in',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->profile = $this->documents->create(DocType::named('pos_profile'), ['profile_name' => 'Erbil till 1', 'company_id' => $this->company->id,
            'warehouse_id' => $this->main, 'customer_id' => $walkIn, 'cash_method_id' => $this->cash, 'methods' => [['payment_method_id' => $this->fib]]], $this->admin);
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan', 'barcodes' => [['barcode' => '6260000000017']],
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '60000'], $this->admin);
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $this->fan, 'qty' => '10', 'basic_rate' => '40000', 't_warehouse_id' => $this->main]]], $this->admin), $this->admin);
        $this->shift = $this->documents->create(DocType::named('pos_shift'), ['pos_profile_id' => $this->profile->id, 'counts' => [['payment_method_id' => $this->cash, 'opening_amount' => '0']]], $this->admin);
    }

    public function test_the_catalogue_has_barcodes_and_prices_and_then_only_changes(): void
    {
        $items = collect($this->getJson(self::HOST."/catalogue/{$this->profile->id}")->assertOk()->json('items'))->keyBy('code');
        $this->assertSame(['Ceiling fan', ['6260000000017'], '60000.000', false, false], [$items['FAN']['name'], $items['FAN']['barcodes'], $items['FAN']['price'], $items['FAN']['batch'], $items['FAN']['serial']]);

        $this->assertSame([], $this->getJson(self::HOST."/catalogue/{$this->profile->id}?since=".urlencode(now()->addMinute()->toIso8601String()))->json('items'));
    }

    public function test_a_sale_with_cash_and_fib_gives_change_once_however_often_it_is_sent(): void
    {
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/quote", ['lines' => [['item_id' => $this->fan, 'qty' => '2']]])->assertOk()->assertJsonPath('due', '120000.000');

        $sale = ['client_id' => (string) Str::uuid(), 'lines' => [['item_id' => $this->fan, 'qty' => '2']],
            'payments' => [['payment_method_id' => $this->cash, 'amount' => '100000'], ['payment_method_id' => $this->fib, 'amount' => '30000']]];
        $first = $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", $sale)->assertOk()->assertJsonPath('change', '10000.000');
        $again = $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", $sale)->assertOk();
        $this->assertSame($first->json('id'), $again->json('id'), 'Sent twice, sold once');

        $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()->findOrFail($first->json('id'));
        $this->assertSame(['Paid', (int) $this->shift->id, '8.000000'], [$invoice->status, (int) $invoice->pos_shift_id, (string) DB::table('bins')->where(['item_id' => $this->fan, 'warehouse_id' => $this->main])->value('actual_qty')]);
        $shift = $this->documents->update($this->shift->refresh(), ['remarks' => 'x'], $this->admin);
        $this->assertSame(['90000.000', '30000.000'], $this->documents->rows($shift, 'counts')->map(fn ($r) => (string) $r->expected_amount)->all(), 'Cash in the drawer: 100,000 less 10,000 change');

        $this->get(self::HOST."/receipt/{$invoice->id}?change=10000")->assertOk()->assertSee($invoice->name)->assertSee('<svg', false)->assertSee('10,000');
    }

    public function test_a_walk_in_pays_in_full_and_only_cash_gives_change(): void
    {
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", ['client_id' => (string) Str::uuid(), 'lines' => [['item_id' => $this->fan, 'qty' => '1']],
            'payments' => [['payment_method_id' => $this->cash, 'amount' => '50000']]])->assertUnprocessable()->assertJsonPath('errors.payments.0', '10000.000 is still to pay. A walk-in customer pays in full; choose the customer to sell on account.');
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", ['client_id' => (string) Str::uuid(), 'lines' => [['item_id' => $this->fan, 'qty' => '1']],
            'payments' => [['payment_method_id' => $this->fib, 'amount' => '70000']]])->assertUnprocessable()->assertJsonPath('errors.payments.0', 'Only cash can be more than the total (the rest is change). Lower the other amounts.');
        $this->assertSame(0, DB::table('sales_invoices')->count(), 'Nothing half-saved');
    }

    public function test_price_check_and_a_refund_against_the_receipt(): void
    {
        $this->getJson(self::HOST."/shifts/{$this->shift->id}/price/{$this->fan}")->assertOk()->assertJsonPath('price', '60000.000')->assertJsonPath('stock', '10.000000');

        $sold = $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", ['client_id' => (string) Str::uuid(), 'lines' => [['item_id' => $this->fan, 'qty' => '3']],
            'payments' => [['payment_method_id' => $this->cash, 'amount' => '180000']]])->json();
        $sale = $this->getJson(self::HOST."/shifts/{$this->shift->id}/sale?number={$sold['name']}")->assertOk()->json();
        $this->assertSame('3.000000', $sale['lines'][0]['returnable']);

        $refund = ['client_id' => (string) Str::uuid(), 'invoice_id' => $sale['id'], 'payment_method_id' => $this->cash,
            'lines' => [['invoice_detail_id' => $sale['lines'][0]['invoice_detail_id'], 'qty' => '1']]];
        $first = $this->postJson(self::HOST."/shifts/{$this->shift->id}/refund", $refund)->assertOk()->assertJsonPath('grand_total', '60000.000');
        $this->assertSame($first->json('id'), $this->postJson(self::HOST."/shifts/{$this->shift->id}/refund", $refund)->json('id'));

        $shift = $this->documents->update($this->shift->refresh(), ['remarks' => 'x'], $this->admin);
        $this->assertSame('120000.000', (string) $this->documents->rows($shift, 'counts')->first()->expected_amount, '180,000 taken, 60,000 paid back');
        $this->assertSame('8.000000', (string) DB::table('bins')->where(['item_id' => $this->fan, 'warehouse_id' => $this->main])->value('actual_qty'));
    }

    public function test_the_refund_button_shows_what_the_refund_will_be(): void
    {
        $tax = Account::query()->where(['company_id' => $this->company->id, 'account_number' => '2140'])->value('id');
        $this->company->forceFill(['taxes_enabled' => true])->save();
        $this->documents->create(DocType::named('tax_template'), ['template_name' => 'Sales tax', 'company_id' => $this->company->id, 'tax_type' => 'Sales', 'is_default' => true,
            'taxes' => [['account_id' => $tax, 'rate' => '10']]], $this->admin);
        $url = self::HOST."/shifts/{$this->shift->id}";
        $invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->profile->customer_id, 'set_warehouse_id' => $this->main,
            'discount_amount' => '18000', 'items' => [['item_id' => $this->fan, 'qty' => '3']]], $this->admin), $this->admin); // 162,000 and 16,200 tax
        $line = $this->getJson("{$url}/sale?number={$invoice->name}")->assertOk()->json('lines.0.invoice_detail_id');
        $this->company->forceFill(['taxes_enabled' => false])->save(); // the sale's tax comes back all the same

        $ask = fn (string $qty) => ['invoice_id' => $invoice->id, 'lines' => [['invoice_detail_id' => $line, 'qty' => $qty]]];
        $this->postJson("{$url}/refund-quote", $ask('2'))->assertOk()->assertJsonPath('grand_total', '118800.000');
        $this->postJson("{$url}/refund-quote", $ask('9'))->assertOk()->assertJsonPath('grand_total', '178200.000');
        $this->postJson("{$url}/refund-quote", $ask('0'))->assertOk()->assertJsonPath('grand_total', '0.000');
        $this->assertSame(0, DB::table('sales_returns')->count(), 'Asking saves nothing');
        $this->postJson("{$url}/refund", $ask('2') + ['client_id' => (string) Str::uuid(), 'payment_method_id' => $this->cash])->assertOk()->assertJsonPath('grand_total', '118800.000');

        // Without a receipt: today's price and today's taxes.
        $this->company->forceFill(['taxes_enabled' => true])->save();
        $this->postJson("{$url}/refund-quote", ['without_receipt' => true, 'lines' => [['item_id' => $this->fan, 'qty' => '1']]])->assertOk()->assertJsonPath('grand_total', '66000.000');
        $this->postJson("{$url}/refund-quote", ['invoice_id' => 999999, 'lines' => []])->assertNotFound();
    }

    public function test_only_the_cashier_uses_their_open_shift(): void
    {
        $other = app(UserManager::class)->create(['name' => 'Other', 'email' => 'other@acme.test', 'password' => 'secret-secret-1', 'is_admin' => true]);
        $this->actingAs($other)->postJson(self::HOST."/shifts/{$this->shift->id}/quote", ['lines' => []])->assertNotFound();
    }
}
