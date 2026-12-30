<?php

namespace Tests\Feature\Selling;

use App\Dashboard\HomeFigures;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Reports\Selling\AccountsReceivableReport;
use App\Selling\Controllers\CustomerAdjustmentController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** What a customer owes, changed without an invoice, and the "Connections" tab of the customer's page (Aga, 2026-12-30). */
class CustomerAdjustmentTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $service;

    private int $expense;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->expense = (int) Account::query()->where(['company_id' => $this->company->id, 'root_type' => 'Expense', 'is_group' => false])->orderBy('id')->value('id');
    }

    public function test_an_old_balance_is_added_and_a_payment_settles_it(): void
    {
        $adjustment = $this->adjust(CustomerAdjustmentController::MORE, '50000', 'Opening Balance', ['account_id' => null]);

        $this->assertSame(['0.000', '50000.000', '50000.000'], [(string) $adjustment->balance_before, (string) $adjustment->balance_after, (string) $adjustment->outstanding_amount]);
        $this->assertSame('3900', Account::query()->find($adjustment->account_id)->account_number, 'The chart\'s own account for old balances');
        $this->assertSame('50000.000', $this->balance());
        $this->assertSame('0.000', bcadd((string) DB::table('gl_entries')->where(['voucher_type' => 'customer_adjustment', 'voucher_id' => $adjustment->id])->selectRaw('sum(debit) - sum(credit) as d')->value('d'), '0', 3));
        $this->assertSame('50000.000', $this->receivable());
        $this->assertSame(0, bccomp('50000', (new HomeFigures($this->admin))->outstanding('sales'), 3));

        $payment = $this->pay('80000');
        $this->assertSame('50000.000', (string) $payment->party_outstanding, 'The payment says what is owed, old balance included');
        $this->press($payment, 'allocateCredit');
        $this->assertSame(['0.000', '50000.000'], [(string) $adjustment->refresh()->outstanding_amount, (string) $payment->refresh()->advance_used]);
        $this->assertSame(['-30000.000', '-30000.000'], [$this->balance(), $this->receivable()]);

        $this->documents->cancel($adjustment, $this->admin);
        $this->assertSame(['0.000', '0.000'], [(string) $adjustment->refresh()->outstanding_amount, (string) $payment->refresh()->advance_used], 'The payment\'s money is free again');
        $this->assertSame(['-80000.000', '-80000.000'], [$this->balance(), $this->receivable()]);
    }

    public function test_a_forgiven_debt_comes_off_the_oldest_invoices_and_the_rest_stays_as_credit(): void
    {
        $first = $this->sell('30000');
        $second = $this->sell('20000');
        $adjustment = $this->adjust(CustomerAdjustmentController::LESS, '40000', 'Bad Debt');

        $this->assertSame(['Paid', 'Partly Paid', '10000.000'], [$first->refresh()->status, $second->refresh()->status, (string) $second->outstanding_amount]);
        $this->assertSame(['50000.000', '10000.000', '40000.000'], [(string) $adjustment->balance_before, (string) $adjustment->balance_after, (string) $adjustment->credit_used]);
        $this->assertSame(['10000.000', '10000.000'], [$this->balance(), $this->receivable()]);

        $more = $this->adjust(CustomerAdjustmentController::LESS, '15000', 'Goodwill Discount');
        $this->assertSame(['10000.000', '-5000.000'], [(string) $more->credit_used, $this->receivable()], 'More than they owe: the rest is their credit');

        // The credit is used on the next invoice, and cancelling makes the invoices owe again.
        $third = $this->sell('8000');
        $this->press($third, 'useCredit');
        $this->assertSame('3000.000', (string) $third->refresh()->outstanding_amount);
        $this->documents->cancel($more->refresh(), $this->admin);
        $this->assertSame(['8000.000', '10000.000'], [(string) $third->refresh()->outstanding_amount, (string) $second->refresh()->outstanding_amount]);
        $this->documents->cancel($adjustment->refresh(), $this->admin);
        $this->assertSame(['Unpaid', '58000.000', '58000.000'], [$first->refresh()->status, $this->balance(), $this->receivable()]);
    }

    public function test_the_account_is_remembered_per_reason_and_mistakes_are_explained(): void
    {
        $this->assertErrors(fn () => $this->adjust(CustomerAdjustmentController::LESS, '1000', 'Bad Debt', ['account_id' => null]), 'account_id', 'Choose the account for this reason');
        $this->adjust(CustomerAdjustmentController::LESS, '1000', 'Bad Debt');
        $this->assertSame($this->expense, (int) $this->adjust(CustomerAdjustmentController::LESS, '1000', 'Bad Debt', ['account_id' => null])->account_id);

        $cash = (int) Account::query()->where(['company_id' => $this->company->id, 'account_type' => 'Cash', 'is_group' => false])->value('id');
        $this->assertErrors(fn () => $this->adjust(CustomerAdjustmentController::LESS, '1000', 'Bad Debt', ['account_id' => $cash]), 'account_id', 'make a Payment');
        $this->assertErrors(fn () => $this->adjust(CustomerAdjustmentController::LESS, '-5', 'Bad Debt'), 'amount', 'more than 0');
        $this->assertErrors(fn () => $this->adjust(CustomerAdjustmentController::MORE, '5', 'Correction', ['remarks' => null]), 'remarks', 'Say why');
    }

    public function test_the_button_on_the_customer_page_makes_and_submits_it(): void
    {
        $page = 'http://acme.zanix.test/next/d/customer/'.$this->customer;
        $ask = ['direction' => CustomerAdjustmentController::MORE, 'amount' => '٢٥٠٠٠', 'reason' => 'Opening Balance', 'posting_date' => now()->toDateString()];

        $this->from($page)->post($page.'/actions/adjustBalance', ['data' => ['reason' => 'Other'] + $ask])->assertSessionHasErrors('data.remarks');
        $this->assertSame(0, DB::table('customer_adjustments')->count(), 'Refused: nothing is left behind');
        $this->from($page)->post($page.'/actions/adjustBalance', ['data' => $ask])->assertSessionHasNoErrors();
        $this->assertSame('25000.000', $this->balance());

        $this->signIn(['customer' => ['read', 'write']]);
        $this->assertNotContains('adjustBalance', array_column($this->page()['actions'], 'name'));
        $this->post($page.'/actions/adjustBalance', ['data' => $ask])->assertNotFound();
        $this->assertSame('25000.000', $this->balance(), 'Without the permission nothing changes');
    }

    public function test_the_customer_page_opens_on_connections_with_the_money_and_latest_documents(): void
    {
        $this->sell('19500');
        $cancelled = $this->sell('7000');
        $this->documents->cancel($cancelled, $this->admin);
        $this->pay('4500');
        $this->adjust(CustomerAdjustmentController::MORE, '1000', 'Opening Balance', ['account_id' => null]);

        $props = $this->page();
        $this->assertSame(['Basic Info', 'Contact', 'Payment & Credit', 'Address', 'Default Accounts', 'Status'], array_column($props['layout'], 'label'));
        $this->assertSame('name', $props['layout'][0]['sections'][0]['columns'][0][0]['name'], 'The ID leads the first tab');
        $cards = collect($props['extras']['overview']['cards'])->keyBy('label');
        $this->assertSame(['Total Sold', 'Outstanding Receivable', 'Total Received', 'We Owe Customer', 'Sales Returns'], $cards->keys()->all());
        $this->assertStringContainsString('19,500', $cards['Total Sold']['value']);
        $this->assertSame('1 invoice', $cards['Total Sold']['sub'], 'A cancelled invoice isn\'t a sale');
        $this->assertStringContainsString('16,000', $cards['Outstanding Receivable']['value']);
        $this->assertStringContainsString('4,500', $cards['Total Received']['value']);

        [$invoices, $payments, $adjustments] = $props['extras']['overview']['sections'];
        $this->assertSame([$cancelled->name, '—', 'Cancelled'], [$invoices['rows'][0]['name'], $invoices['rows'][0]['cells'][2]['text'], $invoices['rows'][0]['cells'][3]['text']]);
        $this->assertSame(['Unpaid', 'amber'], [$invoices['rows'][1]['cells'][3]['text'], $invoices['rows'][1]['cells'][2]['tone']]);
        $this->assertStringContainsString('customer_id='.$this->customer, $invoices['url']);
        $this->assertSame('Cash', $payments['rows'][0]['cells'][1]['text']);
        $this->assertCount(1, $adjustments['rows']);
    }

    public function test_connections_shows_only_what_the_user_may_see(): void
    {
        $this->sell('19500');

        $this->signIn(['customer' => ['read']]);
        $this->assertNull($this->page()['extras']['overview'], 'Opening a customer doesn\'t show their money');

        $this->signIn(['customer' => ['read'], 'payment_entry' => ['read']]);
        $overview = $this->page()['extras']['overview'];
        $this->assertSame(['Outstanding Receivable', 'Total Received', 'We Owe Customer'], array_column($overview['cards'], 'label'));
        $this->assertCount(1, $overview['sections']);
    }

    private function page(): array
    {
        return $this->get('http://acme.zanix.test/next/d/customer/'.$this->customer)->assertOk()->viewData('page')['props'];
    }

    /** @param array<string, list<string>> $may */
    private function signIn(array $may): void
    {
        static $n = 0;
        $n++;
        $role = app(RoleManager::class)->create("Clerk {$n}");
        app(RoleManager::class)->setPermissions($role, collect($may)->mapWithKeys(fn ($p, $name) => [DocType::named($name)->id => $p])->all());
        $user = app(UserManager::class)->create(['name' => "Clerk {$n}", 'email' => "clerk{$n}@acme.test", 'password' => 'secret-secret-1']);
        $user->roles()->attach($role);

        session()->flush(); // the session belongs to whoever was signed in before
        $this->actingAs($user);
    }

    private function adjust(string $direction, string $amount, string $reason, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('customer_adjustment'), $extra + ['customer_id' => $this->customer, 'company_id' => $this->company->id,
            'direction' => $direction, 'amount' => $amount, 'reason' => $reason, 'account_id' => $this->expense], $this->admin), $this->admin)->refresh();
    }

    private function sell(string $rate): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'company_id' => $this->company->id,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]]], $this->admin), $this->admin)->refresh();
    }

    private function pay(string $amount): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Receive', 'customer_id' => $this->customer, 'company_id' => $this->company->id,
            'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => $amount]]], $this->admin), $this->admin)->refresh();
    }

    private function press(Document $document, string $action): void
    {
        $this->post("http://acme.zanix.test/next/d/{$document->docType()->name}/{$document->id}/actions/{$action}", ['data' => []])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function balance(): string
    {
        return CustomerAdjustmentController::balance($this->company->id, $this->customer);
    }

    private function receivable(): string
    {
        return bcadd(app(AccountsReceivableReport::class)->run(['company_id' => $this->company->id], $this->admin)->totals['outstanding'] ?? '0', '0', 3);
    }

    private function assertErrors(callable $fn, string $field, string $contains): void
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, implode(' ', $e->errors()[$field] ?? ['(no error on '.$field.': '.json_encode($e->errors()).')']));

            return;
        }
        $this->fail("Expected an error on {$field}.");
    }
}
