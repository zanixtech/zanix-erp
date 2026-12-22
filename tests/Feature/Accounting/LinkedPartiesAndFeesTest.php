<?php

namespace Tests\Feature\Accounting;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Reports\Selling\LinkedPartyBalanceReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LinkedPartiesAndFeesTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-JAFF', 'supplier_name' => 'Jaff Home',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
    }

    public function test_a_customer_who_is_also_a_supplier_shows_one_net_balance(): void
    {
        $customer = $this->customer('C-JAFF', ['linked_supplier_id' => $this->supplier]);
        $service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $customer,
            'items' => [['item_id' => $service, 'qty' => '1', 'rate' => '500000']]], $this->admin), $this->admin);
        $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), ['supplier_id' => $this->supplier,
            'items' => [['item_id' => $service, 'qty' => '1', 'rate' => '300000', 'expense_account_id' => $this->account('5700')->id]]], $this->admin), $this->admin);

        $row = app(LinkedPartyBalanceReport::class)->run(['company_id' => $this->company->id], $this->admin)->rows[0];
        $this->assertSame(['Jaff Home', '500000.000', '300000.000', '200000.000', 'They owe you'], [$row['supplier'], $row['they_owe'], $row['we_owe'], $row['net'], $row['direction']]);

        try {
            $this->customer('C-OTHER', ['linked_supplier_id' => $this->supplier]);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already linked to customer Jaff Home', $e->errors()['linked_supplier_id'][0]);
        }
    }

    public function test_an_exchange_office_fee_comes_out_of_its_account_into_the_fee_account(): void
    {
        $usd = (int) DB::table('currencies')->where('code', 'USD')->value('id');
        $officeAccount = Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1123', 'account_name' => 'Erbil Exchange Office',
            'parent_account_id' => $this->account('1120')->id, 'root_type' => 'Asset', 'account_type' => 'Bank', 'account_currency_id' => $usd]);
        $office = $this->documents->create(DocType::named('payment_method'), ['method_name' => 'Erbil Exchange (USD)', 'company_id' => $this->company->id,
            'account_id' => $officeAccount->id, 'fee_account_id' => $this->account('5700')->id], $this->admin)->id;
        $this->documents->create(DocType::named('currency_exchange'), ['rate_date' => now()->toDateString(), 'from_currency_id' => $usd, 'to_currency_id' => $this->company->default_currency_id, 'exchange_rate' => '1470'], $this->admin);

        $payment = $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Pay', 'supplier_id' => $this->supplier,
            'lines' => [['payment_method_id' => $office, 'amount' => '20000', 'fee' => '60']]], $this->admin), $this->admin);

        $this->assertSame(['29400000.000', '88200.000'], [(string) $payment->total_paid, (string) $payment->total_fees]);
        $office = DB::table('gl_entries')->where(['voucher_type' => 'payment_entry', 'voucher_id' => $payment->id, 'account_id' => $officeAccount->id]);
        $this->assertSame(['20060.000', '29488200.000'], [bcadd((string) (clone $office)->sum('credit_in_account_currency'), '0', 3), bcadd((string) (clone $office)->sum('credit'), '0', 3)], '$20,000 to the supplier and $60 fee');
        $this->assertSame('88200.000', bcadd((string) DB::table('gl_entries')->where(['voucher_id' => $payment->id, 'voucher_type' => 'payment_entry', 'account_id' => $this->account('5700')->id])->sum('debit'), '0', 3));
        $this->assertSame('29400000.000', bcadd((string) DB::table('gl_entries')->where(['voucher_id' => $payment->id, 'voucher_type' => 'payment_entry', 'party_type' => 'supplier'])->sum('debit'), '0', 3), 'The supplier gets exactly $20,000');
    }

    public function test_a_fee_needs_the_methods_fee_account(): void
    {
        try {
            $this->documents->create(DocType::named('payment_entry'), ['payment_type' => 'Pay', 'supplier_id' => $this->supplier,
                'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => '1000', 'fee' => '10']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Cash has no fee account', $e->errors()['lines.0.fee'][0]);
        }
    }

    private function customer(string $code, array $extra): int
    {
        return $this->documents->create(DocType::named('customer'), $extra + ['name' => $code, 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
    }
}
