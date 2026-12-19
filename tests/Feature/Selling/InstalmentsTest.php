<?php

namespace Tests\Feature\Selling;

use App\Mail\NoticeMail;
use App\Messaging\EmailSettings;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Notifications\InstalmentsDue;
use App\Reports\Selling\AccountsReceivableReport;
use App\Reports\Selling\LatePayersReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class InstalmentsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $fridge;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-SARA', 'customer_name' => 'Sara Ahmed', 'phone' => '07501234567', 'email' => 'sara@example.com',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->fridge = $this->documents->create(DocType::named('item'), ['name' => 'FRIDGE', 'item_name' => 'Fridge', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }

    public function test_a_fridge_with_a_down_payment_and_ten_monthly_instalments(): void
    {
        $invoice = $this->sell('1200000', ['instalment_count' => 10, 'down_payment' => '200000', 'paid_now_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')]);

        $schedule = $this->documents->rows($invoice, 'payment_schedule');
        $this->assertCount(11, $schedule);
        $this->assertSame([now()->toDateString(), '200000.000', '0.000'], [$schedule[0]->due_date->toDateString(), (string) $schedule[0]->payment_amount, (string) $schedule[0]->outstanding], 'The down payment was taken now');
        $this->assertSame([now()->addMonthNoOverflow()->toDateString(), '100000.000'], [$schedule[1]->due_date->toDateString(), (string) $schedule[1]->payment_amount]);
        $this->assertSame(now()->addMonthsNoOverflow(10)->toDateString(), $schedule[10]->due_date->toDateString());
        $this->assertSame(['1000000.000', 'Partly Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status]);
    }

    public function test_uneven_instalments_round_to_the_currency_and_the_last_takes_the_rest(): void
    {
        $invoice = $this->sell('1000000', ['instalment_count' => 3]);

        $this->assertSame(['333333.000', '333333.000', '333334.000'], $this->documents->rows($invoice, 'payment_schedule')->map(fn ($r) => (string) $r->payment_amount)->all());
    }

    public function test_staff_and_the_customer_are_reminded_once_before_the_due_date(): void
    {
        Notification::fake();
        Mail::fake();
        (new EmailSettings(mode: EmailSettings::PLATFORM))->save();
        config(['zanix.platform_email' => true]);
        $this->sell('300000', ['instalment_count' => 3, 'instalment_start' => now()->addDays(2)->toDateString()]);

        $this->artisan('zanix:selling:remind-instalments')->assertSuccessful();
        $this->artisan('zanix:selling:remind-instalments')->assertSuccessful();

        Notification::assertSentToTimes($this->admin, InstalmentsDue::class, 1);
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail) => $mail->hasTo('sara@example.com') && str_contains($mail->messageText, '100,000'));
        Mail::assertSentCount(1);
    }

    public function test_late_payers_are_listed_with_how_late_they_are(): void
    {
        $this->travelTo(now()->subMonths(3));
        $invoice = $this->sell('600000', ['instalment_count' => 6]);
        $this->travelBack();

        $row = app(LatePayersReport::class)->run(['company_id' => $this->company->id, 'instalments_only' => true], $this->admin)->rows[0];
        $this->assertSame(['Sara Ahmed', '07501234567', $invoice->name, '2', '200000.000', '600000.000'], [$row['customer'], $row['phone'], $row['invoice'], $row['count'], $row['late'], $row['still_owed']]);
    }

    public function test_the_aging_report_ages_each_instalment_by_its_own_due_date(): void
    {
        $this->travelTo(now()->subDays(75));
        $invoice = $this->sell('600000', ['instalment_count' => 6]); // monthly from a month after: two are late, four not yet due
        $this->travelBack();

        $row = collect(app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id], $this->admin)->rows)->firstWhere('voucher', $invoice->name);
        $this->assertSame(['600000.000', '400000.000', '100000.000', '100000.000', '0', '0'], [$row['outstanding'], $row['not_due'], $row['b30'], $row['b60'], $row['b90'], $row['b90p']],
            'Not all 600,000 is "not due": two instalments are late');
        $this->assertSame((int) now()->subDays(75)->addMonthNoOverflow()->startOfDay()->diffInDays(now()->startOfDay()), (int) $row['days'], 'Late since the oldest unpaid instalment');
    }

    public function test_instalments_are_checked(): void
    {
        try {
            $this->sell('100000', ['instalment_count' => 2, 'down_payment' => '100000']);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('down_payment', $e->errors());
        }
    }

    private function sell(string $rate, array $extra): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $this->customer,
            'items' => [['item_id' => $this->fridge, 'qty' => '1', 'rate' => $rate]]], $this->admin), $this->admin);
    }
}
