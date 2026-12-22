<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Notifications\ChequesDue;
use App\Selling\Controllers\ChequeController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class ChequesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $bank;

    private Document $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        // Cheques are dated days ahead; mid-year keeps those dates inside the company's one fiscal year (late December they fell into the next).
        $this->travelTo(now()->setDate(now()->year, 6, 15)->startOfDay());

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->bank = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'RT Bank', 'company_id' => $this->company->id,
            'account_id' => $this->account('1121')], $this->admin)->id;
        $service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->invoice = $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer,
            'items' => [['item_id' => $service, 'qty' => '1', 'rate' => '500000']]], $this->admin), $this->admin);
    }

    public function test_a_received_cheque_waits_then_clears_into_the_bank(): void
    {
        // The cheque clears 11 days later: stay mid-year, so in late December that isn't in a year the company has no fiscal year for.
        $this->travelTo(now()->startOfYear()->addMonths(6));
        $payment = $this->receiveCheque('125', now()->addDays(10)->toDateString());

        $this->assertSame(['0.000', 'Paid'], [(string) $this->invoice->refresh()->outstanding_amount, $this->invoice->status], 'The invoice is paid by the cheque');
        $this->assertSame('500000.000', $this->balance('1135'), 'The cheque waits in Cheques Received');
        $cheque = $this->cheque($payment);
        $this->assertSame(['Received', '125', 'In Hand', $payment->name.'-1'], [$cheque->direction, $cheque->cheque_no, $cheque->status, $cheque->name]);

        app(ChequeController::class)->clear($cheque, $this->admin, now()->addDays(11)->toDateString());

        $this->assertSame(['0.000', '500000.000'], [$this->balance('1135'), $this->balance('1121')], 'Cleared: the money is in the bank');
        $this->assertSame('Cleared', $cheque->refresh()->status);
    }

    public function test_a_bounced_cheque_cancels_its_payment_and_the_invoice_is_owed_again(): void
    {
        $payment = $this->receiveCheque('126', now()->toDateString());
        $cheque = $this->cheque($payment);
        app(ChequeController::class)->clear($cheque, $this->admin, now()->toDateString());

        $this->withoutVite();
        $this->post('http://acme.zanix.test/next/d/cheque/'.$cheque->id.'/actions/bounceCheque')->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(['Bounced', 2], [$cheque->refresh()->status, $payment->refresh()->docstatus->value]);
        $this->assertSame(['500000.000', 'Unpaid'], [(string) $this->invoice->refresh()->outstanding_amount, $this->invoice->status]);
        $this->assertSame(['0.000', '0.000'], [$this->balance('1135'), $this->balance('1121')], 'Payment and clearing are both reversed');
    }

    public function test_cheques_come_only_from_payments_and_only_in_company_currency(): void
    {
        try {
            $this->documents->create(DocType::named('cheque'), ['cheque_no' => '1'], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Cheques are made from payments', $e->errors()['cheque_no'][0]);
        }

        $usd = (int) DB::table('currencies')->where('code', 'USD')->value('id');
        $usdBank = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1122', 'account_name' => 'Bank USD',
            'parent_account_id' => $this->account('1120'), 'root_type' => 'Asset', 'account_type' => 'Bank', 'account_currency_id' => $usd]);
        $dollars = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'USD Bank', 'company_id' => $this->company->id, 'account_id' => $usdBank->id], $this->admin)->id;
        $this->documents->create(DocType::named('currency_exchange'), ['rate_date' => now()->toDateString(), 'from_currency_id' => $usd, 'to_currency_id' => $this->company->default_currency_id, 'exchange_rate' => '1470'], $this->admin);
        try {
            $this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer, 'lines' => [['payment_method_id' => $dollars, 'amount' => '100', 'cheque_no' => '9']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cheques are kept in the company\'s currency', $e->errors()['lines.0.cheque_no'][0]);
        }
    }

    public function test_cheques_due_soon_are_reminded_once(): void
    {
        Notification::fake();
        $this->receiveCheque('127', now()->addDays(2)->toDateString());
        $this->receiveCheque('128', now()->addDays(20)->toDateString(), '1');

        $this->artisan('zanix:accounting:remind-cheques')->assertSuccessful();
        $this->artisan('zanix:accounting:remind-cheques')->assertSuccessful();

        Notification::assertSentToTimes($this->admin, ChequesDue::class, 1);
        $this->assertSame(1, DB::table('cheques')->whereNotNull('reminded_at')->count(), 'Only the cheque due within 3 days');
    }

    private function receiveCheque(string $no, string $date, string $amount = '500000'): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer,
            'lines' => [['payment_method_id' => $this->bank, 'amount' => $amount, 'cheque_no' => $no, 'cheque_date' => $date, 'cheque_bank' => 'Kurdistan International Bank']],
            'references' => $amount === '500000' ? [['reference_name' => $this->invoice->name]] : []], $this->admin), $this->admin);
    }

    private function cheque(Document $payment): Document
    {
        return Document::for(DocType::named('cheque'))->newQuery()->where('payment_entry_id', $payment->id)->firstOrFail();
    }

    private function account(string $number): int
    {
        return (int) DB::table('accounts')->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    private function balance(string $number): string
    {
        return bcadd((string) GlEntry::query()->where(['account_id' => $this->account($number), 'is_cancelled' => false])->sum(DB::raw('debit - credit')), '0', 3);
    }
}
