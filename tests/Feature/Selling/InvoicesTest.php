<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class InvoicesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $supplier;

    private int $fan;

    private int $main;

    private int $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
        $this->fan = $this->item('FAN', 'Ceiling fan');
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->list = (int) DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id');
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_id' => $this->list, 'price_list_rate' => '60000'], $this->admin);
    }

    public function test_a_shop_invoice_sells_from_stock_and_posts_the_sale_and_its_cost(): void
    {
        $this->buy('10', '40000');

        $invoice = $this->sell([['item_id' => $this->fan, 'qty' => '2', 'discount_percentage' => '10']]);

        $row = $this->documents->rows($invoice, 'items')->first();
        $this->assertSame(['60000.000', '54000.000', '108000.000'], [$row->price_list_rate, $row->rate, $row->amount], 'Price list price, less 10%');
        $this->assertSame(['108000.000', '108000.000', 'Unpaid'], [$invoice->refresh()->grand_total, $invoice->outstanding_amount, $invoice->status]);
        $this->assertStringStartsWith('ACC-SINV-', $invoice->name);

        $gl = $this->gl($invoice);
        $this->assertSame('108000.000', $gl['1130']['debit'], 'The customer owes it');
        $this->assertSame('108000.000', $gl['4100']['credit']);
        $this->assertSame('80000.000', $gl['5100']['debit'], 'Cost of the two fans sold');
        $this->assertSame('80000.000', $gl['1140']['credit']);
        $this->assertSame((int) $this->customer, (int) GlEntry::query()->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id])->where('debit', '>', 0)->whereNotNull('party_id')->value('party_id'));
        $this->assertSame('8.000000', (string) DB::table('bins')->where(['item_id' => $this->fan, 'warehouse_id' => $this->main])->value('actual_qty'));
    }

    public function test_taxes_on_an_invoice(): void
    {
        $this->company->forceFill(['taxes_enabled' => true])->save();
        $this->documents->create(DocType::named('tax_template'), ['template_name' => 'Sales tax', 'company_id' => $this->company->id, 'tax_type' => 'Sales', 'is_default' => true,
            'taxes' => [['account_id' => $this->account('2140'), 'rate' => '10', 'description' => 'Sales tax 10%']]], $this->admin);
        $service = $this->item('INSTALL', 'Installation', ['is_stock_item' => false]);

        $invoice = $this->sell([['item_id' => $service, 'qty' => '1', 'rate' => '25000']]);

        $this->assertSame(['25000.000', '2500.000', '27500.000'], [$invoice->refresh()->net_total, $invoice->total_taxes, $invoice->grand_total]);
        $this->assertSame('2500.000', $this->gl($invoice)['2140']['credit']);
    }

    public function test_payment_terms_make_a_schedule_and_due_date(): void
    {
        $terms = $this->documents->create(DocType::named('payment_terms_template'), ['template_name' => 'Half now, half in 30 days', 'terms' => [
            ['invoice_portion' => '50', 'credit_days' => '0'], ['invoice_portion' => '50', 'credit_days' => '30'],
        ]], $this->admin);
        $service = $this->item('INSTALL', 'Installation', ['is_stock_item' => false]);

        $invoice = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'posting_date' => '2026-03-01', 'payment_terms_template_id' => $terms->id,
            'items' => [['item_id' => $service, 'qty' => '1', 'rate' => '100000.001']]], $this->admin);

        $schedule = $this->documents->rows($invoice, 'payment_schedule');
        $this->assertSame([['2026-03-01', '50000.001'], ['2026-03-31', '50000.000']], $schedule->map(fn ($r) => [$r->due_date->toDateString(), (string) $r->payment_amount])->all(), 'Exact: the last part takes the rest');
        $this->assertSame('2026-03-31', $invoice->due_date->toDateString());

        try {
            $this->documents->create(DocType::named('payment_terms_template'), ['template_name' => 'Bad', 'terms' => [['invoice_portion' => '60', 'credit_days' => '0']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('The portions add up to 60%; they must add up to 100%.', $e->errors()['terms'][0]);
        }
    }

    public function test_a_bundle_sells_its_components_out_of_stock(): void
    {
        $stand = $this->item('STAND', 'Fan stand');
        $this->buy('5', '40000');
        $this->buy('5', '10000', $stand);
        $set = $this->item('FAN-SET', 'Fan with stand', ['is_stock_item' => false]);
        $this->documents->create(DocType::named('product_bundle'), ['item_id' => $set, 'items' => [['item_id' => $this->fan, 'qty' => '1'], ['item_id' => $stand, 'qty' => '1']]], $this->admin);

        $invoice = $this->sell([['item_id' => $set, 'qty' => '2', 'rate' => '70000']]);

        $this->assertSame('100000.000', $this->gl($invoice)['5100']['debit'], 'Cost = 2 fans + 2 stands');
        $this->assertSame(['3.000000', '3.000000'], [(string) DB::table('bins')->where(['item_id' => $this->fan])->value('actual_qty'), (string) DB::table('bins')->where(['item_id' => $stand])->value('actual_qty')]);
    }

    public function test_a_purchase_invoice_adds_stock_at_its_net_cost_less_withholding(): void
    {
        $category = $this->documents->create(DocType::named('tax_withholding_category'), ['category_name' => 'Suppliers 3%', 'company_id' => $this->company->id, 'rate' => '3', 'account_id' => $this->account('2150')], $this->admin);
        DB::table('suppliers')->where('id', $this->supplier)->update(['tax_withholding_category_id' => $category->id]);

        $invoice = $this->buy('10', '40000');

        $this->assertSame(['400000.000', '12000.000', '388000.000'], [$invoice->refresh()->grand_total, $invoice->withholding_amount, $invoice->outstanding_amount]);
        $gl = $this->gl($invoice);
        $this->assertSame('400000.000', $gl['1140']['debit'], 'Stock at cost');
        $this->assertSame('12000.000', $gl['2150']['credit'], 'Tax withheld from the supplier');
        $this->assertSame('388000.000', $gl['2110']['credit'], 'What is owed to the supplier');
        $this->assertSame('400000.000', (string) DB::table('bins')->where(['item_id' => $this->fan, 'warehouse_id' => $this->main])->value('stock_value'));
    }

    public function test_invoices_in_another_currency_post_in_the_company_currency(): void
    {
        $usd = $this->documents->create(DocType::named('price_list'), ['price_list_name' => 'USD Retail', 'currency_id' => DB::table('currencies')->where('code', 'USD')->value('id'), 'selling' => true], $this->admin);
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->fan, 'price_list_id' => $usd->id, 'price_list_rate' => '45'], $this->admin);
        $this->documents->create(DocType::named('currency_exchange'), ['rate_date' => now()->toDateString(), 'from_currency_id' => DB::table('currencies')->where('code', 'USD')->value('id'),
            'to_currency_id' => $this->company->default_currency_id, 'exchange_rate' => '1470'], $this->admin);
        $this->buy('2', '40000');

        $invoice = $this->sell([['item_id' => $this->fan, 'qty' => '2']], ['price_list_id' => $usd->id]);

        $this->assertSame(['90.000', '132300.000'], [$invoice->refresh()->grand_total, $invoice->base_grand_total]);
        $this->assertSame('132300.000', $this->gl($invoice)['1130']['debit']);
    }

    public function test_invoice_rows_are_checked(): void
    {
        $nameless = $this->item('NOPRICE', 'No price yet');
        try {
            $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'update_stock' => false, 'items' => [
                ['item_id' => $this->fan, 'qty' => '1'], ['item_id' => $nameless, 'qty' => '1.5', 'warehouse_id' => $this->main],
            ]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: Ceiling fan keeps stock. Tick "Update Stock" so this invoice takes it out of stock.', $e->errors()['items.0.item_id'][0]);
            $this->assertSame('Row 2: Piece is counted in whole numbers, so the quantity can\'t have decimals.', $e->errors()['items.1.qty'][0]);
        }

        // A missing price is allowed on a draft and refused on submit.
        $service = $this->item('ADVICE', 'No price yet', ['is_stock_item' => false]);
        $draft = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'update_stock' => false,
            'items' => [['item_id' => $service, 'qty' => '1']]], $this->admin);
        try {
            $this->documents->submit($draft, $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 1: No price yet has no price in Standard Selling. Type the rate, or add its price under Item Price.', $e->errors()['items.0.rate'][0]);
        }

        $this->expectExceptionMessage('has no stock or cost in Main Store');
        $this->sell([['item_id' => $this->fan, 'qty' => '1']]); // nothing in stock
    }

    public function test_cancelling_an_invoice_reverses_stock_and_ledger(): void
    {
        $this->buy('3', '40000');
        $invoice = $this->sell([['item_id' => $this->fan, 'qty' => '2']]);

        $this->documents->cancel($invoice->refresh(), $this->admin);

        $this->assertSame('Cancelled', $invoice->refresh()->status);
        $this->assertSame('3.000000', (string) DB::table('bins')->where(['item_id' => $this->fan])->value('actual_qty'));
        $this->assertSame(0, GlEntry::query()->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'is_cancelled' => false])->count());
    }

    public function test_odd_numbers_are_field_errors_not_a_crash(): void
    {
        // is_numeric() takes these, and the money math used to crash on them before the field checks ran.
        foreach ([
            'items.0.qty' => [['qty' => '1e3'], []],
            'items.0.rate' => [['qty' => '1', 'rate' => ' 5'], []],
            'items.0.discount_percentage' => [['qty' => '1', 'discount_percentage' => '10 '], []],
            'additional_discount_percentage' => [['qty' => '1'], ['additional_discount_percentage' => '1e1']],
            'discount_amount' => [['qty' => '1'], ['discount_amount' => ' 500']],
        ] as $field => [$row, $extra]) {
            try {
                $this->sell([['item_id' => $this->fan] + $row], $extra);
                $this->fail("{$field} was saved");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors(), $field.': '.json_encode($e->errors()));
            }
        }
        $this->assertSame(0, DB::table('sales_invoices')->count());
    }

    private function sell(array $rows, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), $extra + [
            'customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->main, 'items' => $rows,
        ], $this->admin), $this->admin);
    }

    private function buy(string $qty, string $rate, ?int $item = null): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), [
            'supplier_id' => $this->supplier, 'posting_date' => now()->toDateString(), 'set_warehouse_id' => $this->main,
            'items' => [['item_id' => $item ?? $this->fan, 'qty' => $qty, 'rate' => $rate]],
        ], $this->admin), $this->admin);
    }

    private function item(string $code, string $name, array $extra = []): int
    {
        return $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }

    private function account(string $number): int
    {
        return Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    /** @return array<string, array{debit: string, credit: string}> account number => totals */
    private function gl(Document $voucher): array
    {
        return GlEntry::query()->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->id, 'is_cancelled' => false])
            ->groupBy('accounts.account_number')->selectRaw('accounts.account_number, sum(debit) as debit, sum(credit) as credit')->get()
            ->mapWithKeys(fn ($r) => [$r->account_number => ['debit' => bcadd((string) $r->debit, '0', 3), 'credit' => bcadd((string) $r->credit, '0', 3)]])->all();
    }
}
