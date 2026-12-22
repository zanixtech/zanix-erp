<?php

namespace Tests\Feature\Accounting;

use App\Accounting\Controllers\BankStatementController;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Accounting\BankReconciliationReport;
use App\Selling\Controllers\ChequeController;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class BankReconciliationTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->bank = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'RT Bank', 'company_id' => $this->company->id,
            'account_id' => $this->account('1121')->id], $this->admin)->id;
    }

    public function test_statement_lines_match_payments_cheques_and_journal_entries(): void
    {
        $transfer = $this->receive('300000', now()->subDays(5)->toDateString(), ['reference_no' => 'TRF-77']);
        $chequePayment = $this->receive('200000', now()->subDays(6)->toDateString(), lines: ['cheque_no' => '555']);
        $cheque = Document::for(DocType::named('cheque'))->newQuery()->where('payment_entry_id', $chequePayment->id)->sole();
        app(ChequeController::class)->clear($cheque, $this->admin, now()->subDay()->toDateString());
        $charges = $this->documents->submit($this->journal([['5700', '5000', '0'], ['1121', '0', '5000']], ['posting_date' => now()->toDateString()]), $this->admin);

        $this->assertSame(['0.000', '3'], $this->reconciliation(), 'Before: 495,000 in the books, none of it confirmed by the bank');

        $statement = $this->statement([
            ['posting_date' => now()->subDays(3)->toDateString(), 'description' => 'Incoming transfer TRF-77', 'deposit' => '300000'],
            ['posting_date' => now()->toDateString(), 'description' => 'Cheque 555', 'deposit' => '200000'],
            ['posting_date' => now()->toDateString(), 'description' => 'Service charges', 'withdrawal' => '5000'],
        ], closing: '495000');
        $statement = app(BankStatementController::class)->autoMatch($statement, $this->admin);

        $this->assertSame([$transfer->name, $cheque->name, $charges->name], $this->documents->rows($statement, 'lines')->pluck('matched_voucher')->all());
        $this->assertSame([0, 'Matched', '0.000'], [$statement->unmatched, $statement->status, (string) $statement->difference]);

        $this->documents->submit($statement, $this->admin);

        $this->assertSame(['495000.000', '0'], $this->reconciliation(), 'After: the bank confirmed everything');
        try {
            $this->documents->cancel($charges->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('is matched on bank statement '.$statement->name, $e->errors()['docstatus'][0]);
        }
    }

    public function test_a_reference_on_the_statement_picks_the_right_one_of_equal_payments(): void
    {
        $this->receive('100000', now()->subDays(2)->toDateString(), ['reference_no' => 'A-1']);
        $second = $this->receive('100000', now()->subDays(2)->toDateString(), ['reference_no' => 'B-2']);

        $statement = app(BankStatementController::class)->autoMatch($this->statement([
            ['posting_date' => now()->toDateString(), 'description' => 'Transfer ref B-2', 'deposit' => '100000'],
        ], closing: '100000'), $this->admin);

        $this->assertSame($second->name, $this->documents->rows($statement, 'lines')->first()->matched_voucher);
    }

    public function test_submit_needs_every_line_matched_and_the_balances_to_agree(): void
    {
        $this->receive('100000', now()->toDateString());
        $statement = $this->statement([['posting_date' => now()->toDateString(), 'description' => 'Unknown', 'deposit' => '7000']], closing: '7000');
        $this->assertRefused($statement, 'lines aren\'t matched yet');

        try {
            $this->documents->update($statement, ['lines' => [['id' => $this->documents->rows($statement, 'lines')->first()->id, 'matched_voucher' => 'ACC-PAY-NOPE']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has no free entry of 7000.000 on this account', $e->errors()['lines.0.matched_voucher'][0]);
        }

        $statement = app(BankStatementController::class)->autoMatch($this->statement([['posting_date' => now()->toDateString(), 'deposit' => '100000']], closing: '90000'), $this->admin);
        $this->assertRefused($statement, '10000.000 off');
    }

    public function test_a_bank_csv_is_imported(): void
    {
        $statement = $this->statement([], closing: '0');
        $csv = "\xEF\xBB\xBFDate;Description;Reference;Amount\n25/10/2026;Transfer in;T-1;١٢٥٬٠٠٠\n26/10/2026;Fee;;-2,500\n";
        $statement = app(BankStatementController::class)->import($statement, str_replace('٬', ',', $csv), $this->admin);

        $this->assertSame([['2026-10-25', 'T-1', '125000.000', null], ['2026-10-26', null, null, '2500.000']],
            $this->documents->rows($statement, 'lines')->map(fn ($r) => [$r->posting_date->toDateString(), $r->reference, $r->deposit, $r->withdrawal])->all());

        try {
            app(BankStatementController::class)->import($statement, "When,What\n1,2\n", $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('needs a Date column', $e->errors()['file'][0]);
        }
        try {
            app(BankStatementController::class)->import($statement, "Date,Amount\n25/10/2026,about 5\n", $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Line 2: "about5" isn\'t an amount.', $e->errors()['file'][0], 'Checked before it is compared, which used to crash');
        }
    }

    public function test_the_csv_is_uploaded_from_the_statement_page(): void
    {
        Storage::fake('local');
        $statement = $this->statement([], closing: '0');
        $page = 'http://acme.zanix.test/next/d/bank_statement/'.$statement->id;

        $this->withoutVite();
        $import = collect($this->get($page)->inertiaProps('actions'))->firstWhere('name', 'importCsv');
        $this->assertSame([['file', 'file']], array_map(fn ($f) => [$f['name'], $f['type']], $import['fields']));

        // Another kind of file is refused at the field, and nothing is kept.
        $this->from($page)->post($page.'/actions/importCsv', ['data' => ['file' => UploadedFile::fake()->image('statement.png')]])
            ->assertRedirect($page)->assertSessionHasErrors('data.file');
        $this->assertSame([], Storage::disk('local')->allFiles());

        $csv = UploadedFile::fake()->createWithContent('statement.csv', "Date,Description,Deposit,Withdrawal\n2026-10-20,Transfer,50000,\n");
        $this->from($page)->post($page.'/actions/importCsv', ['data' => ['file' => $csv]])->assertRedirect($page)->assertSessionHasNoErrors();

        $this->assertSame(['50000.000'], $this->documents->rows($statement, 'lines')->pluck('deposit')->all());
        $this->assertSame([], Storage::disk('local')->files('imports'), 'The uploaded file is removed');
    }

    private function receive(string $amount, string $date, array $extra = [], array $lines = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('payment_entry'), $extra + ['customer_id' => $this->customer, 'posting_date' => $date,
            'lines' => [$lines + ['payment_method_id' => $this->bank, 'amount' => $amount]]], $this->admin), $this->admin);
    }

    private function statement(array $lines, string $closing): Document
    {
        return $this->documents->create(DocType::named('bank_statement'), ['company_id' => $this->company->id, 'account_id' => $this->account('1121')->id,
            'from_date' => now()->subMonth()->toDateString(), 'to_date' => now()->toDateString(), 'opening_balance' => '0', 'closing_balance' => $closing, 'lines' => $lines], $this->admin);
    }

    /** @return array{0: string, 1: string} the balance the bank should show, and how many entries it hasn't confirmed */
    private function reconciliation(): array
    {
        $result = app(BankReconciliationReport::class)->run(['company_id' => $this->company->id, 'account_id' => $this->account('1121')->id, 'to_date' => now()->toDateString()], $this->admin);

        $rows = $result->rows;

        return [end($rows)['deposit'], (string) (count($rows) - 2)];
    }

    private function assertRefused(Document $statement, string $contains): void
    {
        try {
            $this->documents->submit($statement->refresh(), $this->admin);
            $this->fail('Expected the submit to be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, collect($e->errors())->flatten()->join(' '));
        }
    }
}
