<?php

namespace Tests\Feature\Accounting;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Accounting\PettyCashReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PettyCashTest extends AccountingTestCase
{
    private DocumentService $documents;

    private Account $boxAccount;

    private Document $box;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->boxAccount = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1119', 'account_name' => 'Petty Cash - Erbil shop',
            'parent_account_id' => $this->account('1110')->parent_account_id, 'root_type' => 'Asset', 'account_type' => 'Cash']);
        $this->box = $this->documents->create(DocType::named('petty_cash_box'), ['box_name' => 'Erbil shop', 'company_id' => $this->company->id,
            'account_id' => $this->boxAccount->id, 'custodian' => 'Hawre', 'float_amount' => '200000'], $this->admin);
    }

    public function test_a_box_is_topped_up_spent_and_shown_with_what_tops_it_up(): void
    {
        $this->withoutVite();
        $url = 'http://acme.zanix.test/next/d/petty_cash_box/'.$this->box->id;
        $topUpAction = collect($this->get($url)->inertiaProps('actions'))->firstWhere('name', 'topUp');
        $this->assertSame('200000.000', collect($topUpAction['fields'])->firstWhere('name', 'amount')['value'], 'Filled with what brings the box back to its float');

        $response = $this->post($url.'/actions/topUp', ['data' => ['source_account_id' => $this->account('1110')->id, 'amount' => '200000']]);
        $topUp = Document::for(DocType::named('journal_entry'))->newQuery()->latest('id')->firstOrFail();
        $response->assertRedirect('/next/d/journal_entry/'.$topUp->id)->assertSessionHasNoErrors();
        $this->documents->submit($topUp, $this->admin);
        $this->assertSame('200000.000', $this->balance($this->boxAccount->id));

        $voucher = $this->documents->submit($this->voucher([['account_id' => $this->expense(), 'description' => 'Generator fuel', 'amount' => '25000'],
            ['account_id' => $this->expense(), 'description' => 'Cleaning', 'amount' => '5000']]), $this->admin);

        $this->assertSame(['30000.000', '170000.000'], [(string) $voucher->total, $this->balance($this->boxAccount->id)]);
        $this->assertSame($this->company->id, (int) $voucher->company_id);

        $report = app(PettyCashReport::class)->run(['company_id' => $this->company->id], $this->admin);
        $this->assertSame(['Erbil shop', 'Hawre', '170000.000', '30000.000', '30000.000'],
            [$report->rows[0]['box'], $report->rows[0]['custodian'], $report->rows[0]['balance'], $report->rows[0]['spent'], $report->rows[0]['top_up']]);

        $this->documents->cancel($voucher, $this->admin);
        $this->assertSame('200000.000', $this->balance($this->boxAccount->id), 'Cancelled: the money is back in the box');
    }

    public function test_a_box_cannot_spend_more_than_it_holds(): void
    {
        $voucher = $this->voucher([['account_id' => $this->expense(), 'amount' => '1000']]);
        try {
            $this->documents->submit($voucher, $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('The box Erbil shop has only 0.000, less than 1000.000. Top it up first', $e->errors()['expenses'][0]);
        }
    }

    public function test_each_box_needs_its_own_cash_account_and_expenses_go_to_expense_accounts(): void
    {
        try {
            $this->documents->create(DocType::named('petty_cash_box'), ['box_name' => 'Duhok', 'company_id' => $this->company->id, 'account_id' => $this->boxAccount->id], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Box Erbil shop already uses this account', $e->errors()['account_id'][0]);
        }
        try {
            $this->voucher([['account_id' => $this->account('1121')->id, 'amount' => '1000']]);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('expenses.0.account_id', $e->errors());
        }
    }

    private function voucher(array $expenses): Document
    {
        return $this->documents->create(DocType::named('petty_cash_voucher'), ['petty_cash_box_id' => $this->box->id, 'paid_to' => 'Nawroz Fuel', 'expenses' => $expenses], $this->admin);
    }

    private function expense(): int
    {
        return $this->account('5700')->id;
    }

    private function balance(int $accountId): string
    {
        return bcadd((string) DB::table('gl_entries')->where(['account_id' => $accountId, 'is_cancelled' => false])->sum(DB::raw('debit - credit')), '0', 3);
    }
}
