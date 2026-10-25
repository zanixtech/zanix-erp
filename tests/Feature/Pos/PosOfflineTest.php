<?php

namespace Tests\Feature\Pos;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Metadata\MetadataTestCase;

class PosOfflineTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test/pos-api';

    private DocumentService $documents;

    private Document $shift;

    private int $fan;

    private int $main;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $walkIn = $this->documents->create(DocType::named('customer'), ['name' => 'WALK-IN', 'customer_name' => 'Walk-in',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $profile = $this->documents->create(DocType::named('pos_profile'), ['profile_name' => 'Till', 'company_id' => $this->company->id,
            'warehouse_id' => $this->main, 'customer_id' => $walkIn, 'cash_method_id' => $this->cash], $this->admin);
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '60000'], $this->admin);
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->subDay()->toDateString(),
            'items' => [['item_id' => $this->fan, 'qty' => '1', 'basic_rate' => '40000', 't_warehouse_id' => $this->main]]], $this->admin), $this->admin);
        $this->shift = $this->documents->create(DocType::named('pos_shift'), ['pos_profile_id' => $profile->id, 'counts' => [['payment_method_id' => $this->cash, 'opening_amount' => '0']]], $this->admin);
        DB::table('companies')->where('id', $this->company->id)->update(['allow_negative_stock' => false]);
    }

    public function test_an_offline_sale_is_recorded_at_the_tills_price_on_its_day_once(): void
    {
        $sale = $this->sale('1', '55000', now()->subHours(2));
        $first = $this->postJson(self::HOST."/shifts/{$this->shift->id}/offline", $sale)->assertOk()->assertJsonPath('status', 'done');
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/offline", $sale)->assertOk()->assertJsonPath('name', $first->json('name'));

        $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()->where('name', $first->json('name'))->sole();
        $this->assertSame([true, 'Paid', '55000.000', null, (int) $this->shift->id], [(bool) $invoice->pos_offline, $invoice->status, (string) $invoice->grand_total, $invoice->pos_review, (int) $invoice->pos_shift_id]);
        $this->assertSame(1, DB::table('sales_invoices')->count(), 'Sent twice, recorded once');

        $this->getJson(self::HOST."/shifts/{$this->shift->id}/sale?number=".'OFF-'.strtoupper(substr(str_replace('-', '', $sale['client_id']), 0, 8)))->assertOk()->assertJsonPath('name', $invoice->name);
    }

    public function test_the_earliest_sale_wins_and_the_later_one_is_flagged(): void
    {
        // Online at the counter now: the last fan.
        $online = $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", ['client_id' => (string) Str::uuid(), 'lines' => [['item_id' => $this->fan, 'qty' => '1']],
            'payments' => [['payment_method_id' => $this->cash, 'amount' => '60000']]])->assertOk()->json();
        // Another till sold the same fan offline an hour earlier, and comes back online now.
        $earlier = $this->postJson(self::HOST."/shifts/{$this->shift->id}/offline", $this->sale('1', '60000', now()->subHour()))->assertOk()->assertJsonPath('status', 'done')->json();

        $this->assertNull(DB::table('sales_invoices')->where('name', $earlier['name'])->value('pos_review'), 'The earlier sale wins');
        $this->assertStringContainsString('sold after an earlier offline sale', DB::table('sales_invoices')->where('id', $online['id'])->value('pos_review'));
        $this->assertSame('-1.000000', (string) DB::table('bins')->where(['item_id' => $this->fan, 'warehouse_id' => $this->main])->value('actual_qty'), 'Below zero even though the company blocks it');

        // A later offline sale finds nothing: it goes through, flagged itself.
        $later = $this->postJson(self::HOST."/shifts/{$this->shift->id}/offline", $this->sale('1', '60000', now()->addMinute()))->assertOk()->json();
        $this->assertStringContainsString('sold offline after the stock was gone', DB::table('sales_invoices')->where('name', $later['name'])->value('pos_review'));

        $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()->where('name', $later['name'])->sole();
        $actions = collect(app(SalesInvoiceController::class)->actions())->keyBy('name');
        $this->assertTrue(($actions['markReviewed']->visible)($invoice, $this->admin));
        ($actions['markReviewed']->handler)($invoice, $this->admin, []);
        $this->assertSame($this->admin->name, DB::table('sales_invoices')->where('id', $invoice->id)->value('pos_reviewed_by'));
    }

    public function test_a_sale_that_cant_be_recorded_is_held_never_lost_and_a_closed_shift_still_takes_its_sales(): void
    {
        $phone = $this->documents->create(DocType::named('item'), ['name' => 'PHONE', 'item_name' => 'Phone', 'has_serial_no' => true,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $bad = ['client_id' => (string) Str::uuid(), 'sold_at' => now()->subMinutes(5)->toIso8601String(), 'cash' => '100000',
            'lines' => [['item_id' => $phone, 'qty' => '1', 'rate' => '100000', 'serial_nos' => ['NOT-HERE']]]];
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/offline", $bad)->assertOk()->assertJsonPath('status', 'held');
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/offline", $bad)->assertOk()->assertJsonPath('status', 'held');
        $hold = DB::table('pos_offline_holds')->sole();
        $this->assertStringContainsString('NOT-HERE', $hold->error);
        $this->assertSame(0, DB::table('sales_invoices')->count());

        $rows = $this->documents->rows($this->shift, 'counts');
        $this->documents->submit($this->documents->update($this->shift->refresh(), ['counts' => [['id' => $rows[0]->id, 'payment_method_id' => $this->cash, 'opening_amount' => '0', 'counted_amount' => '0']]], $this->admin), $this->admin);
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/offline", $this->sale('1', '60000', now()->subMinutes(10)))->assertOk()->assertJsonPath('status', 'done');
        $this->postJson(self::HOST."/shifts/{$this->shift->id}/checkout", ['client_id' => (string) Str::uuid(), 'lines' => [['item_id' => $this->fan, 'qty' => '1']]])
            ->assertUnprocessable(); // but no new online sales in a closed shift
    }

    private function sale(string $qty, string $rate, $at): array
    {
        return ['client_id' => (string) Str::uuid(), 'sold_at' => $at->toIso8601String(), 'cash' => bcmul($qty, $rate, 3), 'lines' => [['item_id' => $this->fan, 'qty' => $qty, 'rate' => $rate]]];
    }
}
