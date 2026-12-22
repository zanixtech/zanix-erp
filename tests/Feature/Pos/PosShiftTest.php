<?php

namespace Tests\Feature\Pos;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Pos\PosShiftsReport;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class PosShiftTest extends MetadataTestCase
{
    private DocumentService $documents;

    private Document $profile;

    private int $cash;

    private int $fib;

    private int $walkIn;

    private int $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $wallet = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1117', 'account_name' => 'FIB Wallet',
            'parent_account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1110'])->value('parent_account_id'), 'root_type' => 'Asset', 'account_type' => 'Bank']);
        $this->fib = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'FIB', 'company_id' => $this->company->id, 'account_id' => $wallet->id], $this->admin)->id;
        $this->walkIn = $this->documents->create(DocType::named('customer'), ['name' => 'WALK-IN', 'is_walk_in' => true, 'customer_name' => 'Walk-in',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->profile = $this->documents->create(DocType::named('pos_profile'), ['profile_name' => 'Erbil till 1', 'company_id' => $this->company->id,
            'warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id'), 'customer_id' => $this->walkIn,
            'cash_method_id' => $this->cash, 'methods' => [['payment_method_id' => $this->fib]]], $this->admin);
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
    }

    public function test_a_shift_opens_takes_sales_and_closes_with_the_differences(): void
    {
        $shift = $this->open('50000');
        $this->assertSame('50000.000', (string) $this->documents->rows($shift, 'counts')->first()->opening_amount, 'The opening cash is kept from the start');
        $this->assertSame(['Open', $this->admin->name, [$this->cash, $this->fib]], [$shift->status, $shift->cashier, $this->documents->rows($shift, 'counts')->pluck('payment_method_id')->map(fn ($id) => (int) $id)->all()]);

        $this->sale($shift, '120000', $this->cash);
        $this->sale($shift, '30000', $this->fib);

        $rows = $this->documents->rows($shift, 'counts');
        $shift = $this->documents->update($shift->refresh(), ['counts' => [
            ['id' => $rows[0]->id, 'payment_method_id' => $this->cash, 'opening_amount' => '50000', 'counted_amount' => '165000'],
            ['id' => $rows[1]->id, 'payment_method_id' => $this->fib, 'opening_amount' => '0', 'counted_amount' => '30000'],
        ]], $this->admin);
        $this->documents->submit($shift, $this->admin);

        $shift->refresh();
        $this->assertSame(['Closed', 2, '150000.000', '-5000.000'], [$shift->status, $shift->invoice_count, (string) $shift->total_sales, (string) $shift->total_difference]);
        $this->assertSame([['170000.000', '-5000.000'], ['30000.000', '0.000']],
            $this->documents->rows($shift, 'counts')->map(fn ($r) => [(string) $r->expected_amount, (string) $r->difference])->all(), '5,000 cash missing');

        $report = app(PosShiftsReport::class)->run(['company_id' => $this->company->id, 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString()], $this->admin);
        $this->assertSame(['-5000.000', 'Cash', '-5000.000'], [$report->rows[0]['difference'], $report->rows[1]['shift'], (string) $report->rows[1]['difference']]);
    }

    public function test_refunds_in_the_shift_lower_the_cash_expected(): void
    {
        $shift = $this->open('0');
        $invoice = $this->sale($shift, '100000', $this->cash);
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $return = $this->documents->update($return, ['refund_mode' => 'Refund', 'payment_method_id' => $this->cash], $this->admin);
        DB::table('sales_returns')->where('id', $return->id)->update(['pos_shift_id' => $shift->id]);
        $this->documents->submit($return->refresh(), $this->admin);

        $shift = $this->documents->update($shift->refresh(), ['remarks' => 'checked'], $this->admin);
        $this->assertSame('0.000', (string) $this->documents->rows($shift, 'counts')->first()->expected_amount);
        $this->assertSame('0.000', (string) $shift->total_sales);
    }

    public function test_one_open_shift_per_cashier_and_every_method_counted_before_closing(): void
    {
        $shift = $this->open('10000');
        try {
            $this->open('0');
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString("You already have shift {$shift->name} open on this till", $e->errors()['pos_profile_id'][0]);
        }
        try {
            $this->documents->submit($shift, $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Count every method before closing the shift: Cash, FIB. Enter 0 where there is nothing.', $e->errors()['counts'][0]);
        }
    }

    private function open(string $cash): Document
    {
        return $this->documents->create(DocType::named('pos_shift'), ['pos_profile_id' => $this->profile->id,
            'counts' => [['payment_method_id' => $this->cash, 'opening_amount' => $cash]]], $this->admin);
    }

    /** A till sale in the shift (the POS screen sets the shift; here it is set before submitting). */
    private function sale(Document $shift, string $rate, int $method): Document
    {
        $invoice = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->walkIn, 'paid_now_method_id' => $method,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]]], $this->admin);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['pos_shift_id' => $shift->id]);

        return $this->documents->submit($invoice->refresh(), $this->admin);
    }
}
