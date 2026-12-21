<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Selling\LoyaltyReport;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\Loyalty;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class LoyaltyTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $program = $this->documents->create(DocType::named('loyalty_program'), ['program_name' => 'Zanix Club', 'company_id' => $this->company->id, 'amount_per_point' => '10000',
            'point_value' => '100', 'expiry_days' => 30, 'expense_account_id' => DB::table('accounts')->where(['company_id' => $this->company->id, 'account_number' => '5700'])->value('id')], $this->admin)->id;
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-SARA', 'phone' => self::uniquePhone(), 'customer_name' => 'Sara Ahmed', 'loyalty_program_id' => $program,
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Individual')->value('id') ?? DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
    }

    public function test_points_are_earned_spent_and_counted(): void
    {
        $this->assertSame(25, (int) $this->sell('250000')->loyalty_points);

        $invoice = $this->sell('100000', ['redeem_points' => 20]);
        $this->assertSame(['2000.000', '98000.000', 'Partly Paid', 9], [(string) $invoice->loyalty_amount, (string) $invoice->outstanding_amount, $invoice->status, (int) $invoice->loyalty_points],
            'Points earned on what is really paid: 98,000');
        $this->assertSame('2000.000', bcadd((string) DB::table('gl_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'is_cancelled' => false,
            'account_id' => DB::table('accounts')->where(['company_id' => $this->company->id, 'account_number' => '5700'])->value('id')])->sum('debit'), '0', 3));
        $this->assertSame(14, $this->balance());

        $row = app(LoyaltyReport::class)->run(['company_id' => $this->company->id], $this->admin)->rows[0];
        $this->assertSame(['34', '20', '14', '1400.000'], [$row['earned'], $row['spent'], $row['balance'], $row['value']]);
    }

    public function test_points_with_paid_now_and_cancelling_gives_them_back(): void
    {
        $this->sell('300000');
        $invoice = $this->sell('50000', ['redeem_points' => 10, 'paid_now_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')]);

        $this->assertSame(['0.000', 'Paid'], [(string) $invoice->outstanding_amount, $invoice->status]);
        $this->assertSame('49000.000', (string) DB::table('payment_entries')->where('paid_with_id', $invoice->id)->value('total_paid'), 'Cash takes only what the points left');

        $this->documents->cancel($invoice, $this->admin);
        $this->assertSame(30, $this->balance(), 'The 10 spent are back and the 4 earned are gone');
    }

    public function test_points_expire_and_returns_take_their_share_back(): void
    {
        $invoice = $this->sell('200000');
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $row = $this->documents->rows($return, 'items')->first();
        $return = $this->documents->submit($this->documents->update($return, ['items' => [['id' => $row->id, 'item_id' => $this->service, 'qty' => '0.5']]], $this->admin), $this->admin);
        $this->assertSame(10, $this->balance());

        $this->documents->cancel($return, $this->admin);
        $this->assertSame(20, $this->balance());

        $this->travel(31)->days();
        $this->assertSame(0, $this->balance(), 'Expired after 30 days');
    }

    public function test_spending_is_checked(): void
    {
        $this->sell('100000');
        try {
            $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'redeem_points' => 50,
                'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '100000']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('The customer has 10 points to spend.', $e->errors()['redeem_points'][0]);
        }
    }

    private function sell(string $rate, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $this->customer,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]]], $this->admin), $this->admin)->refresh();
    }

    private function balance(): int
    {
        return app(Loyalty::class)->balance($this->customer, now()->toDateString());
    }
}
