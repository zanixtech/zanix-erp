<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Selling\Controllers\CustomerBalanceTransferController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** Customer Balance Transfer (Hunar, 2026-12-24): what customers owe moves to another receivable account, customer by customer. */
class CustomerBalanceTransferTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $receivable;

    private int $newrozDebtors;

    private int $newroz;

    private int $fan;

    private int $cash;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);

        $this->receivable = $this->id('1130');
        $this->newrozDebtors = $this->documents->create(DocType::named('account'), ['account_name' => 'Newroz Debtors', 'account_number' => '1131', 'company_id' => $this->company->id,
            'parent_account_id' => Account::query()->find($this->receivable)->parent_account_id, 'root_type' => 'Asset', 'account_type' => 'Receivable'], $this->admin)->id;
        $this->newroz = $this->documents->create(DocType::named('territory'), ['territory_name' => 'Jaffhome Newroz', 'is_group' => false,
            'accounts' => [['company_id' => $this->company->id, 'receivable_account_id' => $this->newrozDebtors]]], $this->admin)->id;
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');

        $this->main = $main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_rate' => '60000',
            'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id')], $this->admin);
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), ['supplier_id' => $supplier, 'set_warehouse_id' => $main,
            'items' => [['item_id' => $this->fan, 'qty' => '10', 'rate' => '40000']]], $this->admin), $this->admin);
    }

    public function test_it_moves_what_a_customer_owes_and_keeps_their_invoices_in_the_new_account(): void
    {
        $customer = $this->customer('C-1');
        $first = $this->sell($customer);
        $second = $this->sell($customer);
        $this->pay($customer, '20000', $first->name);
        $this->assertSame('100000.000', $this->balance($this->receivable, $customer));

        $this->moveToNewroz($customer);
        $transfer = $this->documents->create(DocType::named('customer_balance_transfer'), $this->header(), $this->admin);
        $rows = $this->documents->rows($transfer, 'customers');
        $this->assertSame([[$customer, '100000.000']], $rows->map(fn ($r) => [(int) $r->customer_id, (string) $r->amount])->all(), 'Left empty, it fills in the moved customer with their balance');
        $this->assertSame('100000.000', (string) $transfer->total_amount);

        $transfer = $this->documents->submit($transfer, $this->admin);
        $this->assertSame('0.000', $this->balance($this->receivable, $customer));
        $this->assertSame('100000.000', $this->balance($this->newrozDebtors, $customer));
        $this->assertSame([$customer], GlEntry::query()->where(['voucher_type' => 'customer_balance_transfer', 'voucher_id' => $transfer->id])->pluck('party_id')->unique()->values()->all(),
            'The customer is on both lines, so statements and aging follow');

        $this->assertSame([$this->newrozDebtors, $this->newrozDebtors], [(int) $first->refresh()->receivable_account_id, (int) $second->refresh()->receivable_account_id]);
        $this->assertSame([$first->name, $second->name], $this->documents->rows($transfer, 'documents')->pluck('document_name')->all(), 'The transfer lists the documents it moved');

        // Before the transfer this payment was refused (the invoice was owed in the old account); now it posts to Newroz Debtors.
        $payment = $this->pay($customer, '60000', $second->name);
        $this->assertSame('60000.000', (string) GlEntry::query()->where(['voucher_type' => 'payment_entry', 'voucher_id' => $payment->id, 'account_id' => $this->newrozDebtors])->sum('credit'));
        $this->assertSame('40000.000', $this->balance($this->newrozDebtors, $customer));
        $this->assertSame('0.000', (string) $second->refresh()->outstanding_amount);
    }

    public function test_credit_the_customer_has_moves_too(): void
    {
        $customer = $this->customer('C-2');
        $this->pay($customer, '5000');
        $this->moveToNewroz($customer);

        $transfer = $this->documents->submit($this->documents->create(DocType::named('customer_balance_transfer'), $this->header(), $this->admin), $this->admin);
        $this->assertSame('-5000.000', (string) $this->documents->rows($transfer, 'customers')->first()->amount);
        $this->assertSame('0.000', $this->balance($this->receivable, $customer));
        $this->assertSame('-5000.000', $this->balance($this->newrozDebtors, $customer));
    }

    public function test_it_says_what_to_fix(): void
    {
        $customer = $this->customer('C-3');
        $this->sell($customer);

        $this->assertErrors(fn () => $this->documents->create(DocType::named('customer_balance_transfer'), $this->header(), $this->admin),
            'customers', 'No customer has a balance in');
        $this->assertErrors(fn () => $this->documents->create(DocType::named('customer_balance_transfer'), $this->header(['customers' => [['customer_id' => $customer]]]), $this->admin),
            'customers.0.customer_id', 'receivable account isn\'t');
        $this->assertErrors(fn () => $this->documents->create(DocType::named('customer_balance_transfer'), $this->header(['to_account_id' => $this->receivable]), $this->admin),
            'to_account_id', 'same as the From account');

        $this->moveToNewroz($customer);
        $this->assertErrors(fn () => $this->documents->create(DocType::named('customer_balance_transfer'), $this->header(['posting_date' => now()->subDay()->toDateString()]), $this->admin),
            'customers', 'No customer has a balance in', 'Nothing was owed the day before the sale');
    }

    public function test_cancelling_keeps_the_two_accounts_apart(): void
    {
        $customer = $this->customer('C-4');
        $invoice = $this->sell($customer);
        $this->moveToNewroz($customer);
        $transfer = $this->documents->submit($this->documents->create(DocType::named('customer_balance_transfer'), $this->header(), $this->admin), $this->admin);

        $this->assertErrors(fn () => $this->documents->cancel($invoice->refresh(), $this->admin), 'docstatus', 'moved to another account after');

        $payment = $this->pay($customer, '10000', $invoice->name);
        $this->assertErrors(fn () => $this->documents->cancel($transfer->refresh(), $this->admin), 'docstatus', $payment->name);

        $this->documents->cancel($payment, $this->admin);
        $this->documents->cancel($transfer->refresh(), $this->admin);
        $this->assertSame($this->receivable, (int) $invoice->refresh()->receivable_account_id, 'The invoice is back in its old account');
        $this->assertSame('60000.000', $this->balance($this->receivable, $customer));
        $this->assertSame('0.000', $this->balance($this->newrozDebtors, $customer));

        $this->documents->cancel($invoice->refresh(), $this->admin);
        $this->assertSame('0.000', $this->balance($this->receivable, $customer));
    }

    public function test_the_balances_come_from_the_books(): void
    {
        $customer = $this->customer('C-5');
        $this->sell($customer);
        $this->assertSame([$customer => ['60000.000', '60000.000']],
            CustomerBalanceTransferController::balances($this->company->id, $this->receivable, now()->toDateString(), [$customer]));
    }

    private function header(array $extra = []): array
    {
        return $extra + ['company_id' => $this->company->id, 'posting_date' => now()->toDateString(), 'from_account_id' => $this->receivable, 'to_account_id' => $this->newrozDebtors];
    }

    private function sell(int $customer): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer, 'company_id' => $this->company->id, 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $this->fan, 'qty' => '1']]], $this->admin), $this->admin)->refresh();
    }

    private function pay(int $customer, string $amount, ?string $invoice = null): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Receive', 'customer_id' => $customer, 'company_id' => $this->company->id,
            'lines' => [['payment_method_id' => $this->cash, 'amount' => $amount]],
            'references' => $invoice ? [['reference_name' => $invoice, 'allocated_amount' => $amount]] : []], $this->admin), $this->admin);
    }

    private function customer(string $code): int
    {
        return $this->documents->create(DocType::named('customer'), ['name' => $code, 'phone' => self::uniquePhone(), 'customer_name' => "{$code} shop",
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
    }

    private function moveToNewroz(int $customer): void
    {
        $this->documents->update(DocType::named('customer')->newDocumentQuery()->findOrFail($customer), ['territory_id' => $this->newroz], $this->admin);
    }

    private function balance(int $account, int $customer): string
    {
        $row = GlEntry::query()->where(['account_id' => $account, 'party_type' => 'customer', 'party_id' => $customer, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit) - sum(credit), 0) as b')->first();

        return bcadd((string) $row->b, '0', 3);
    }

    private function assertErrors(callable $fn, string $field, string $contains, string $message = ''): void
    {
        try {
            $fn();
            $this->fail($message ?: "Expected an error on {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), $message.' '.json_encode($e->errors()));
            $this->assertStringContainsString($contains, $e->errors()[$field][0], $message);
        }
    }

    private function id(string $number): int
    {
        return (int) Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }
}
