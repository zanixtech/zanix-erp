<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Reports\Selling\AccountsReceivableReport;
use App\Selling\Controllers\PaymentEntryController;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class PaymentsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $service;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->cash = (int) DB::table('payment_methods')->where(['company_id' => $this->company->id, 'method_name' => 'Cash'])->value('id');
    }

    public function test_one_payment_settles_several_invoices_oldest_first_and_keeps_the_rest_as_an_advance(): void
    {
        $first = $this->invoice('100000', '2026-01-10');
        $second = $this->invoice('50000', '2026-02-10');

        $payment = $this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer, 'lines' => [['payment_method_id' => $this->cash, 'amount' => '120000']]], $this->admin);
        $payment = app(PaymentEntryController::class)->fetchOutstanding($payment, $this->admin);
        $refs = $this->documents->rows($payment, 'references');
        $this->assertSame([[$first->name, '100000.000'], [$second->name, '20000.000']], $refs->map(fn ($r) => [$r->reference_name, (string) $r->allocated_amount])->all());
        $this->documents->submit($payment, $this->admin);

        $this->assertSame(['Paid', '0.000'], [$first->refresh()->status, (string) $first->outstanding_amount]);
        $this->assertSame(['Partly Paid', '30000.000'], [$second->refresh()->status, (string) $second->outstanding_amount]);
        $this->assertSame('0.000', $payment->refresh()->unallocated_amount);
        $this->assertSame('30000.000', $this->partyBalance(), 'Receivable 150,000 − 120,000 still owed');
    }

    public function test_an_advance_stays_on_the_customers_account(): void
    {
        $payment = $this->pay([['payment_method_id' => $this->cash, 'amount' => '75000']]);

        $this->assertSame('75000.000', $payment->unallocated_amount);
        $credit = GlEntry::query()->where(['voucher_type' => 'payment_entry', 'voucher_id' => $payment->id, 'party_type' => 'customer'])->value('credit');
        $this->assertSame('75000.000', $credit);

        $report = app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id], $this->admin);
        $this->assertSame('-75000.000', $report->totals['outstanding'], 'The advance reduces what the customer owes');
    }

    public function test_a_usd_invoice_paid_at_a_better_rate_posts_an_exchange_gain(): void
    {
        $usd = DB::table('currencies')->where('code', 'USD')->value('id');
        $this->rate($usd, now()->subDays(10)->toDateString(), '1460');
        $invoice = $this->invoice('100', now()->subDays(10)->toDateString(), ['currency_id' => $usd]);
        $this->assertSame('146000.000', $invoice->refresh()->base_grand_total);

        $this->rate($usd, now()->toDateString(), '1480');
        $bank = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1123', 'account_name' => 'Cash USD',
            'parent_account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1120'])->value('id'), 'root_type' => 'Asset', 'account_currency_id' => $usd]);
        $usdCash = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'Cash USD', 'account_id' => $bank->id, 'company_id' => $this->company->id], $this->admin)->id;

        $payment = $this->pay([['payment_method_id' => $usdCash, 'amount' => '100']], [['reference_name' => $invoice->name]]);

        $this->assertSame(['148000.000', '2000.000', '0.000'], [$payment->total_paid, $payment->exchange_difference, $payment->unallocated_amount]);
        $this->assertSame('Paid', $invoice->refresh()->status);
        $gl = GlEntry::query()->where(['voucher_type' => 'payment_entry', 'voucher_id' => $payment->id])->get()->keyBy('account_id');
        $this->assertSame('146000.000', $gl[$this->account('1130')]->credit, 'Cleared at the booked rate');
        $this->assertSame('2000.000', $gl[$this->account('5800')]->credit, 'The difference is a gain');
        $this->assertSame('100.000', $gl[$bank->id]->debit_in_account_currency, 'The USD account received 100 dollars');
    }

    public function test_dollars_paid_at_the_invoices_own_rate_clear_it_with_no_exchange_difference(): void
    {
        [$usd, $usdCash, $bank] = $this->usdCash();
        $this->rate($usd, now()->subDays(10)->toDateString(), '1460');
        $invoice = $this->invoice('100', now()->subDays(10)->toDateString(), ['currency_id' => $usd]);
        $this->rate($usd, now()->toDateString(), '1480');

        // The money came in at 1,460 (e.g. "paid now" on the invoice): no gain, no loss and no advance left over.
        $payment = $this->pay([['payment_method_id' => $usdCash, 'amount' => '100', 'exchange_rate' => '1460']], [['reference_name' => $invoice->name]]);

        $this->assertSame(['146000.000', '0.000', '0.000'], [$payment->total_paid, $payment->exchange_difference, $payment->unallocated_amount]);
        $this->assertSame('Paid', $invoice->refresh()->status);
        $this->assertSame('0.000', $this->partyBalance());
    }

    public function test_add_payment_on_a_dollar_invoice_takes_the_days_rate_and_books_the_real_gain(): void
    {
        $this->actingAs($this->admin);
        [$usd, $usdCash] = $this->usdCash();
        $this->rate($usd, now()->subDays(10)->toDateString(), '1460');
        $invoice = $this->invoice('100', now()->subDays(10)->toDateString(), ['currency_id' => $usd]);
        $this->rate($usd, now()->toDateString(), '1480');

        app(SalesInvoiceController::class)->addPayment($invoice->refresh(), $this->admin,
            ['amount' => '100', 'posting_date' => now()->toDateString(), 'payment_method_id' => $usdCash]);

        $payment = DocType::named('payment_entry')->newDocumentQuery()->where('customer_id', $this->customer)->sole();
        $this->assertSame(['148000.000', '2000.000', '0.000'], [$payment->total_paid, $payment->exchange_difference, $payment->unallocated_amount]);
        $this->assertSame('0.000', $this->partyBalance(), 'No advance left behind');
    }

    public function test_a_payment_in_two_currencies(): void
    {
        $usd = DB::table('currencies')->where('code', 'USD')->value('id');
        $this->rate($usd, now()->toDateString(), '1470');
        $bank = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1123', 'account_name' => 'Cash USD',
            'parent_account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1120'])->value('id'), 'root_type' => 'Asset', 'account_currency_id' => $usd]);
        $usdCash = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'Cash USD', 'account_id' => $bank->id, 'company_id' => $this->company->id], $this->admin)->id;
        $invoice = $this->invoice('197000', now()->toDateString());

        $payment = $this->pay([['payment_method_id' => $usdCash, 'amount' => '100'], ['payment_method_id' => $this->cash, 'amount' => '50000']], [['reference_name' => $invoice->name]]);

        $this->assertSame('197000.000', $payment->total_paid, '$100 × 1,470 + 50,000 IQD');
        $this->assertSame('Paid', $invoice->refresh()->status);
    }

    public function test_customer_withholding_counts_towards_the_invoice(): void
    {
        $category = $this->documents->create(DocType::named('tax_withholding_category'), ['category_name' => 'Oil companies 3.3%', 'company_id' => $this->company->id,
            'rate' => '3.3', 'account_id' => $this->account('1170')], $this->admin);
        DB::table('customers')->where('id', $this->customer)->update(['tax_withholding_category_id' => $category->id]);
        $invoice = $this->invoice('10000000', now()->toDateString());

        $payment = $this->pay([['payment_method_id' => $this->cash, 'amount' => '9670000']], [['reference_name' => $invoice->name]], ['withholding_amount' => '330000']);

        $this->assertSame('Paid', $invoice->refresh()->status, '9.67M paid + 330,000 withheld');
        $this->assertSame('330000.000', GlEntry::query()->where(['voucher_id' => $payment->id, 'voucher_type' => 'payment_entry', 'account_id' => $this->account('1170')])->value('debit'));
    }

    public function test_payments_are_checked_and_cancelling_restores_the_invoice(): void
    {
        $invoice = $this->invoice('100000', now()->toDateString());

        try {
            $this->pay([['payment_method_id' => $this->cash, 'amount' => '50000']], [['reference_name' => $invoice->name, 'allocated_amount' => '150000'], ['reference_name' => 'NOPE']]);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame("Row 1: only 100000.000 is outstanding on {$invoice->name}.", $e->errors()['references.0.allocated_amount'][0]);
            $this->assertSame('Row 2: NOPE isn\'t a submitted invoice of this customer.', $e->errors()['references.1.reference_name'][0]);
        }

        $payment = $this->pay([['payment_method_id' => $this->cash, 'amount' => '40000']], [['reference_name' => $invoice->name]]);
        $this->assertSame('Partly Paid', $invoice->refresh()->status);

        try {
            $this->documents->cancel($invoice->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame("Payments are allocated to this invoice ({$payment->name}). Cancel them first.", $e->errors()['docstatus'][0]);
        }

        $this->documents->cancel($payment->refresh(), $this->admin);
        $this->assertSame(['Unpaid', '100000.000'], [$invoice->refresh()->status, (string) $invoice->outstanding_amount]);
        $this->assertSame('100000.000', (string) DB::table('payment_schedules')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->sum('outstanding'));
    }

    public function test_empty_number_fields_save_as_zero_not_a_crash(): void
    {
        // The form sends a number left empty as null (production ZX-TFX2GYTP: Tax Withheld by Customer).
        $invoice = $this->invoice('100000', now()->toDateString());
        $payment = $this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer, 'withholding_amount' => null,
            'lines' => [['payment_method_id' => $this->cash, 'amount' => '40000', 'fee' => null]],
            'references' => [['reference_name' => $invoice->name]]], $this->admin);

        $this->assertSame('0.000', (string) $payment->withholding_amount);
        $this->documents->update($payment, ['withholding_amount' => null, 'remarks' => 'Cash at the shop'], $this->admin);
        $this->assertSame('0.000', (string) $payment->refresh()->withholding_amount);
        $this->documents->submit($payment, $this->admin);
        $this->assertSame('60000.000', (string) $invoice->refresh()->outstanding_amount);
    }

    public function test_an_allocation_that_is_not_a_number_is_a_field_error_not_a_crash(): void
    {
        $invoice = $this->invoice('100000', now()->toDateString());

        foreach (['1,000', '1٬000', 'all'] as $typed) {
            try {
                $this->pay([['payment_method_id' => $this->cash, 'amount' => '50000']], [['reference_name' => $invoice->name, 'allocated_amount' => $typed]]);
                $this->fail("{$typed} was saved");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('references.0.allocated_amount', $e->errors(), $typed);
                $this->assertStringContainsString('must be a number', $e->errors()['references.0.allocated_amount'][0]);
            }
        }
        $this->assertSame('100000.000', (string) $invoice->refresh()->outstanding_amount);
    }

    public function test_get_outstanding_adds_only_the_invoices_the_money_reaches(): void
    {
        $first = $this->invoice('100000', now()->subDays(20)->toDateString());
        $second = $this->invoice('50000', now()->subDays(10)->toDateString());
        $this->invoice('20000', now()->toDateString());
        $controller = app(PaymentEntryController::class);

        // 120,000 against 170,000 owed: the third invoice isn't reached, so it isn't added (it used to be, and the save refused it).
        $payment = $this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer, 'lines' => [['payment_method_id' => $this->cash, 'amount' => '120000']]], $this->admin);
        $payment = $controller->fetchOutstanding($payment, $this->admin);
        $refs = $this->documents->rows($payment, 'references');
        $this->assertSame([[$first->name, '100000.000'], [$second->name, '20000.000']], $refs->map(fn ($r) => [$r->reference_name, (string) $r->allocated_amount])->all());

        // Nothing left of the money: nothing more to add, and the message says what to do.
        $errors = $this->refused(fn () => $controller->fetchOutstanding($payment, $this->admin));
        $this->assertStringContainsString('Nothing is left of the payment', $errors['references'][0]);

        // The rest of what is owed, then nothing left to fetch.
        $this->documents->submit($payment, $this->admin);
        $rest = $controller->fetchOutstanding($this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer, 'lines' => [['payment_method_id' => $this->cash, 'amount' => '50000']]], $this->admin), $this->admin);
        $this->assertSame(['30000.000', '20000.000'], $this->documents->rows($rest, 'references')->map(fn ($r) => (string) $r->allocated_amount)->all());
        $this->documents->submit($rest, $this->admin);
        $last = $this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer, 'lines' => [['payment_method_id' => $this->cash, 'amount' => '10']]], $this->admin);
        $this->assertStringContainsString('no other unpaid invoices', $this->refused(fn () => $controller->fetchOutstanding($last, $this->admin))['references'][0]);
    }

    public function test_odd_input_is_a_field_error_not_a_crash(): void
    {
        $invoice = $this->invoice('100000', now()->toDateString());
        $cases = [
            'lines.0.amount' => [[['payment_method_id' => $this->cash, 'amount' => '100 ']], [], []],
            'lines.0.amount ' => [[['payment_method_id' => $this->cash, 'amount' => '1e3']], [], []],
            'lines.0.fee' => [[['payment_method_id' => $this->cash, 'amount' => '100', 'fee' => ' 5']], [], []],
            'withholding_amount' => [[['payment_method_id' => $this->cash, 'amount' => '100']], [], ['withholding_amount' => '1e2']],
            'references.0.allocated_amount' => [[['payment_method_id' => $this->cash, 'amount' => '100']], [['reference_name' => $invoice->name, 'allocated_amount' => '50 ']], []],
            'lines.0.payment_method_id' => [[['payment_method_id' => 'Cash', 'amount' => '100']], [], []],
            'customer_id' => [[['payment_method_id' => $this->cash, 'amount' => '100']], [], ['customer_id' => 'C-JAFF']],
            'posting_date' => [[['payment_method_id' => $this->cash, 'amount' => '100']], [], ['posting_date' => '31/12/2026']],
        ];
        foreach ($cases as $field => [$lines, $refs, $extra]) {
            $this->assertArrayHasKey(trim($field), $this->refused(fn () => $this->pay($lines, $refs, $extra)), $field);
        }

        // A dollar invoice paid with a typed rate of 0 used to divide by zero.
        [$usd, $usdCash] = $this->usdCash();
        $this->rate($usd, now()->subDays(5)->toDateString(), '1460');
        $dollars = $this->invoice('100', now()->subDays(5)->toDateString(), ['currency_id' => $usd]);
        foreach (['0', '-1'] as $rate) {
            $errors = $this->refused(fn () => $this->pay([['payment_method_id' => $usdCash, 'amount' => '50', 'exchange_rate' => $rate]], [['reference_name' => $dollars->name]]));
            $this->assertStringContainsString('must be more than 0', $errors['lines.0.exchange_rate'][0], $rate);
        }
        $this->assertSame(['100000.000', '100.000'], [(string) $invoice->refresh()->outstanding_amount, (string) $dollars->refresh()->outstanding_amount]);

        // JSON numbers from the API still count.
        $payment = $this->pay([['payment_method_id' => $this->cash, 'amount' => 30000.5]], [['reference_name' => $invoice->name, 'allocated_amount' => 30000]]);
        $this->assertSame(['30000.500', '30000.000', '0.500'], [(string) $payment->total_paid, (string) $payment->total_allocated, (string) $payment->unallocated_amount]);
    }

    public function test_an_amount_too_large_to_keep_is_explained_not_a_crash(): void
    {
        // 19 digits: more than decimal(21, 3) holds.
        $errors = $this->refused(fn () => $this->pay([['payment_method_id' => $this->cash, 'amount' => '1234567890123456789']]));
        $this->assertSame('Amount in row 1 of Money is too large: at most 18 digits before the decimal point. Check it for extra zeros.', $errors['lines.0.amount'][0]);
        $this->assertNotNull($this->pay([['payment_method_id' => $this->cash, 'amount' => '999999999999999999']])->id, '18 digits fit');

        // The amount fits, but not once it is worked out in dinars: 10^15 dollars at 1,460.
        [$usd, $usdCash] = $this->usdCash();
        $this->rate($usd, now()->toDateString(), '1460');
        $errors = $this->refused(fn () => $this->pay([['payment_method_id' => $usdCash, 'amount' => '1000000000000000']]));
        $this->assertStringStartsWith('Amount (Company Currency) in row 1 of Money is too large', $errors['lines.0.base_amount'][0]);
        $this->assertSame(1, DB::table('payment_entries')->count(), 'Nothing more was saved');
    }

    public function test_the_receivable_report_ages_by_due_date(): void
    {
        $this->invoice('100000', now()->subDays(45)->toDateString());
        $this->invoice('20000', now()->toDateString());

        $report = app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id], $this->admin);

        $this->assertSame(['120000.000', '20000.000', '100000.000'], [$report->totals['outstanding'], $report->totals['not_due'], $report->totals['b60']]);
        $this->assertSame('45', $report->rows[0]['days']);
        $summary = app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id, 'summary' => true], $this->admin);
        $this->assertCount(1, $summary->rows);
    }

    private function invoice(string $rate, string $date, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $extra + [
            'customer_id' => $this->customer, 'posting_date' => $date, 'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]],
        ], $this->admin), $this->admin);
    }

    private function pay(array $lines, array $references = [], array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('payment_entry'), $extra + [
            'customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'lines' => $lines, 'references' => $references,
        ], $this->admin), $this->admin)->refresh();
    }

    /** @return array{0: int, 1: int, 2: Account} */
    private function usdCash(): array
    {
        $usd = (int) DB::table('currencies')->where('code', 'USD')->value('id');
        $bank = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1123', 'account_name' => 'Cash USD',
            'parent_account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1120'])->value('id'), 'root_type' => 'Asset', 'account_currency_id' => $usd]);

        return [$usd, $this->documents->create(DocType::named('payment_method'), ['method_name' => 'Cash USD', 'account_id' => $bank->id, 'company_id' => $this->company->id], $this->admin)->id, $bank];
    }

    private function rate(int $currency, string $date, string $rate): void
    {
        $this->documents->create(DocType::named('currency_exchange'), ['rate_date' => $date, 'from_currency_id' => $currency, 'to_currency_id' => $this->company->default_currency_id, 'exchange_rate' => $rate], $this->admin);
    }

    private function account(string $number): int
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    /** @return array<string, list<string>> */
    private function refused(callable $save): array
    {
        try {
            $save();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Zanix saved it.');
    }

    private function partyBalance(): string
    {
        $receivable = GlEntry::query()->where(['party_type' => 'customer', 'party_id' => $this->customer, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');

        return bcadd((string) $receivable, '0', 3);
    }
}
