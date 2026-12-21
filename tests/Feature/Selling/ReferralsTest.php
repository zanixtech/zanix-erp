<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Reports\Selling\ReferralReport;
use App\Selling\Approvals;
use App\Selling\Controllers\SalesInvoiceController;
use App\Selling\Referrals;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class ReferralsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $service;

    private int $owed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->owed = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '2195', 'account_name' => 'Referral Rewards Owed',
            'parent_account_id' => $this->account('2110')->parent_account_id, 'root_type' => 'Liability'])->id;
    }

    public function test_the_discount_comes_off_the_whole_invoice_and_the_reward_is_owed_then_paid(): void
    {
        $this->code(['code' => 'HAWRE10', 'discount_value' => '10', 'reward_type' => 'Fixed Amount', 'reward_amount' => '5000']);
        $invoice = $this->documents->submit($this->invoice('hawre10', [['100000', '1'], ['50000', '1']]), $this->admin);

        $this->assertSame(['HAWRE10', '15000.000', '150000.000', '135000.000'], [$invoice->referral_code_id ? DB::table('referral_codes')->where('id', $invoice->referral_code_id)->value('code') : null,
            (string) $invoice->referral_discount, (string) $invoice->total, (string) $invoice->grand_total]);
        $this->assertSame('135000.000', bcadd((string) DB::table('gl_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'account_id' => $this->account('4100')->id])->sum('credit'), '0', 3), 'Sales are booked after the discount');

        $reward = $this->reward($invoice);
        $this->assertSame(['Owed', '5000.000', '-5000.000'], [$reward->status, (string) $reward->amount, $this->balance($this->owed)]);

        app(Referrals::class)->pay($reward, $this->account('1110')->id, now()->toDateString());
        $this->assertSame(['Paid', '0.000'], [$reward->refresh()->status, $this->balance($this->owed)]);

        $row = app(ReferralReport::class)->run(['company_id' => $this->company->id, 'from_date' => now()->startOfYear()->toDateString(), 'to_date' => now()->endOfYear()->toDateString()], $this->admin)->rows[0];
        $this->assertSame(['HAWRE10', '1', '135000.000', '15000.000', '0', '5000.000'], [$row['key'], $row['invoices'], $row['sales'], $row['discount'], $row['owed'], $row['paid']]);

        try {
            $this->documents->cancel($invoice->refresh(), $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('was already paid or given', $e->errors()['docstatus'][0]);
        }
    }

    public function test_codes_are_checked_and_the_usage_limit_holds(): void
    {
        $this->code(['code' => 'ONCE', 'discount_value' => '5', 'usage_limit' => 1, 'valid_upto' => now()->addMonth()->toDateString()]);
        $this->documents->submit($this->invoice('ONCE', [['100000', '1']]), $this->admin);

        foreach ([['ONCE', 'has already been used 1 times'], ['NOPE', 'There is no referral code "NOPE"']] as [$code, $message]) {
            try {
                $this->invoice($code, [['100000', '1']]);
                $this->fail();
            } catch (ValidationException $e) {
                $this->assertStringContainsString($message, $e->errors()['referral_code'][0]);
            }
        }
    }

    public function test_percent_and_later_decided_rewards_and_cancelling(): void
    {
        $this->code(['code' => 'INSTA', 'source_type' => 'Campaign', 'source_name' => 'Instagram October', 'reward_type' => 'Percent of Sales', 'reward_percent' => '2']);
        $invoice = $this->documents->submit($this->invoice('INSTA', [['135000', '1']]), $this->admin);
        $this->assertSame('2700.000', (string) $this->reward($invoice)->amount);

        $this->documents->cancel($invoice, $this->admin);
        $this->assertSame(['Cancelled', '0.000'], [$this->reward($invoice)->status, $this->balance($this->owed)]);

        $this->code(['code' => 'LATER', 'reward_type' => 'Decided Later']);
        $reward = $this->reward($this->documents->submit($this->invoice('LATER', [['100000', '1']]), $this->admin));
        $this->assertSame(['Pending', null], [$reward->status, $reward->amount]);
        app(Referrals::class)->setAmount($reward, '7000');
        $this->assertSame(['Owed', '-7000.000'], [$reward->refresh()->status, $this->balance($this->owed)]);
    }

    public function test_a_product_reward_leaves_stock(): void
    {
        $fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Fan', 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $fan, 'qty' => '3', 'basic_rate' => '40000', 't_warehouse_id' => $main]]], $this->admin), $this->admin);
        $this->code(['code' => 'FANGIFT', 'reward_type' => 'Product', 'reward_item_id' => $fan, 'reward_qty' => '1']);

        $reward = $this->reward($this->documents->submit($this->invoice('FANGIFT', [['100000', '1']]), $this->admin));
        app(Referrals::class)->give($reward, $main, now()->toDateString(), $this->admin);

        $this->assertSame('Given', $reward->refresh()->status);
        $this->assertSame('2.000000', (string) DB::table('bins')->where(['item_id' => $fan, 'warehouse_id' => $main])->value('actual_qty'));
        $this->assertSame('40000.000', $this->balance($this->account('5700')->id), 'Charged to the reward expense at cost');
    }

    public function test_a_return_refunds_the_discounted_price_and_the_discount_counts_against_the_role_limit(): void
    {
        $this->code(['code' => 'TEN', 'discount_value' => '10']);
        $invoice = $this->documents->submit($this->invoice('TEN', [['100000', '1']]), $this->admin);
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->admin);
        $this->assertSame('90000.000', (string) $return->grand_total);

        $roles = app(RoleManager::class);
        $role = $roles->create('Cashier');
        $roles->setControls($role, '5', false);
        $cashier = app(UserManager::class)->create(['name' => 'Cashier', 'email' => 'cashier@acme.test', 'password' => 'secret-secret-1']);
        $cashier->roles()->attach($role);
        $this->assertCount(1, app(Approvals::class)->needed($this->invoice('TEN', [['100000', '1']]), $cashier));
    }

    private function code(array $values): void
    {
        $this->documents->create(DocType::named('referral_code'), $values + ['company_id' => $this->company->id, 'source_type' => 'Person', 'source_name' => 'Hawre',
            'discount_type' => 'Percentage', 'reward_type' => 'None', 'expense_account_id' => $this->account('5700')->id, 'payable_account_id' => $this->owed], $this->admin);
    }

    /** @param list<array{0: string, 1: string}> $lines rate, qty */
    private function invoice(string $code, array $lines): Document
    {
        return $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'referral_code' => $code,
            'items' => array_map(fn ($l) => ['item_id' => $this->service, 'rate' => $l[0], 'qty' => $l[1]], $lines)], $this->admin);
    }

    private function reward(Document $invoice): Document
    {
        return Document::for(DocType::named('referral_reward'))->newQuery()->where('sales_invoice_id', $invoice->id)->sole();
    }

    private function account(string $number): Account
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->sole();
    }

    private function balance(int $accountId): string
    {
        return bcadd((string) DB::table('gl_entries')->where(['account_id' => $accountId, 'is_cancelled' => false])->sum(DB::raw('debit - credit')), '0', 3);
    }
}
