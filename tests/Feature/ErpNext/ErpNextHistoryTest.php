<?php

namespace Tests\Feature\ErpNext;

use App\ErpNext\RowLinks;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Tenant;
use App\Models\User;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TenantTestCase;

class ErpNextHistoryTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setBusinessClock(); // the imported fiscal years end with 2026
        ErpNextFixture::make();
        ErpNextFixture::withHistory();
    }

    public function test_every_submitted_document_comes_over_with_erpnexts_own_entries_and_the_books_match(): void
    {
        $this->import()->expectsOutputToContain('✓ The books match ERPNext')->assertSuccessful();

        $this->tenant()->run(function () {
            $id = fn (string $table, string $name) => (int) DB::table($table)->where('name', $name)->value('id');

            $invoice = DB::table('sales_invoices')->where('name', 'ACC-SINV-2025-00005')->sole();
            $this->assertSame('Rebin', DB::table('sales_persons')->where('id', $invoice->sales_person_id)->value('person_name'), 'The invoice\'s salesperson, from its Sales Team');
            $this->assertSame(['66000.000', '26000.000', 'Partly Paid', 1, '6000.000'], [$invoice->grand_total, $invoice->outstanding_amount, $invoice->status, (int) $invoice->docstatus, $invoice->total_taxes]);
            $this->assertSame([['MILK', '4.000000', '15000.000', '60000.000']], DB::table('sales_invoice_items')->join('items', 'items.id', '=', 'item_id')->where('parent_id', $invoice->id)
                ->get(['items.name', 'qty', 'rate', 'amount'])->map(fn ($r) => [$r->name, $r->qty, $r->rate, $r->amount])->all());
            $this->assertSame(['6000.000'], DB::table('invoice_taxes')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->pluck('tax_amount')->all());
            $this->assertSame(['0.000', '26000.000'], DB::table('payment_schedules')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->orderBy('idx')->pluck('outstanding')->all());
            $this->assertSame([], DB::table('sales_invoices')->where('name', 'ACC-SINV-2025-00099')->pluck('id')->all(), 'A draft stays behind');
            $this->assertSame('Erbil Zone 1', DB::table('territories')->where('id', $invoice->territory_id)->value('territory_name'), 'The sale keeps its territory');
            $this->assertSame('Debtors', DB::table('accounts')->where('id', $invoice->receivable_account_id)->value('account_name'), 'Posted to ERPNext\'s "Debit To"');

            $return = DB::table('sales_returns')->where('name', 'ACC-SINV-RET-2025-00001')->sole();
            $this->assertSame([$invoice->id, '15000.000', '15000.000', false], [(int) $return->return_against_id, $return->grand_total, $return->applied_to_invoice, (bool) $return->without_receipt], 'Positive amounts, against its invoice');
            $till = DB::table('sales_returns')->where('name', 'ACC-SINV-RET-2025-00002')->sole();
            $this->assertSame([null, true, 'Refund'], [$till->return_against_id, (bool) $till->without_receipt, $till->refund_mode]);

            $this->assertSame(['60000.000', 'Partly Paid', 'NH-77'], array_values((array) DB::table('purchase_invoices')->where('name', 'ACC-PINV-2025-00001')->first(['outstanding_amount', 'status', 'bill_no'])));
            $this->assertSame(0, DB::table('purchase_invoices')->where('name', 'ACC-PINV-2025-00002')->count(), 'A cancelled bill stays behind');

            $received = DB::table('payment_entries')->where('name', 'ACC-PAY-2025-00007')->sole();
            $method = DB::table('payment_entry_lines')->join('payment_methods', 'payment_methods.id', '=', 'payment_method_id')->where('payment_entry_lines.parent_id', $received->id)->sole();
            $this->assertSame(['Receive', 'Cash - Qaladiza', '25000.000'], [$received->payment_type, $method->method_name, $method->amount], 'A method made for the cash box ERPNext paid into');
            $this->assertSame([['sales_invoice', $invoice->id, '25000.000']], DB::table('payment_entry_references')->where('parent_id', $received->id)->get()
                ->map(fn ($r) => [$r->reference_type, (int) $r->reference_id, $r->allocated_amount])->all());
            $this->assertSame('Cash', DB::table('payment_methods')->where('id', DB::table('payment_entry_lines')->where('parent_id', $id('payment_entries', 'ACC-PAY-2025-00008'))->value('payment_method_id'))->value('method_name'));

            $this->assertSame(['Opening Entry', '1000000.000'], array_values((array) DB::table('journal_entries')->where('name', 'ACC-JV-2025-00003')->first(['entry_type', 'total_debit'])));
            $this->assertSame(2, DB::table('journal_entry_accounts')->where('parent_id', $id('journal_entries', 'ACC-JV-2025-00003'))->count());
            $this->assertSame('Material Transfer', DB::table('stock_entries')->where('name', 'MAT-STE-2025-00002')->value('stock_entry_type'));
            $this->assertSame('Stock Count', DB::table('stock_reconciliations')->where('name', 'MAT-RECO-2025-00001')->value('purpose'));

            // ERPNext's own entries, with the party; cancelled ones stay behind.
            $this->assertSame(20, DB::table('gl_entries')->count(), 'Every live entry; the cancelled bill\'s four stay behind');
            $this->assertSame(['26000.000'], DB::table('gl_entries')->where(['party_type' => 'customer', 'party_id' => $id('customers', 'CUST-0002')])->selectRaw('sum(debit) - sum(credit) as v')->pluck('v')->all());
            $this->assertSame(['sales_return'], DB::table('gl_entries')->where('voucher_no', 'ACC-SINV-RET-2025-00001')->distinct()->pluck('voucher_type')->all());
            // A count is the difference in Zanix, with the counted quantity.
            $count = DB::table('stock_ledger_entries')->where('voucher_type', 'stock_reconciliation')->sole();
            $this->assertSame(['-1.000000', '4.000000', '4.000000'], [$count->actual_qty, $count->reconcile_qty, $count->qty_after_transaction]);
            $this->assertSame([['4', '11000']], json_decode($count->stock_queue, true), 'ERPNext\'s stock queue, so new movements carry on from it');
            $this->assertSame(['4.000000', '44000.000'], array_values((array) DB::table('bins')->where('warehouse_id', DB::table('warehouses')->where('warehouse_name', 'Sofia Center - S')->value('id'))->first(['actual_qty', 'stock_value'])));

            // Numbering carries on after the imported numbers.
            $next = app(DocumentService::class)->create(DocType::named('sales_invoice'), ['customer_id' => $id('customers', 'CUST-0002'), 'posting_date' => '2025-05-01', 'set_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'Sofia Center - S')->value('id'),
                'items' => [['item_id' => $id('items', 'DIAPER'), 'qty' => '1', 'rate' => '5000', 'income_account_id' => DB::table('accounts')->where('account_name', 'Sales')->value('id')]]], User::query()->firstOrFail());
            $this->assertSame('ACC-SINV-2025-00006', $next->name);

            // Kept as it was in ERPNext.
            try {
                app(DocumentService::class)->cancel(Document::for(DocType::named('stock_entry'))->newQuery()->where('name', 'MAT-STE-2025-00002')->sole(), User::query()->firstOrFail());
                $this->fail('An imported stock entry is not cancelled');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('came over from ERPNext and is kept exactly as it was there', $e->errors()['docstatus'][0]);
            }
        });
    }

    public function test_a_return_against_an_imported_invoice_puts_the_goods_and_their_cost_back(): void
    {
        $this->import()->assertSuccessful();

        $this->tenant()->run(function () {
            $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()->where('name', 'ACC-SINV-2025-00005')->sole();
            $row = DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->sole();
            $this->assertSame($row->id, (int) DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id])->value('voucher_detail_id'), 'The movement knows its row');
            $this->assertSame('Cost of Goods Sold', DB::table('accounts')->where('id', $row->expense_account_id)->value('account_name'), 'Where ERPNext posted its cost');

            // ERPNext 15 keeps the batch on the movement only: the row takes it.
            $batch = (int) DB::table('batches')->where('batch_no', 'B-001')->value('id');
            DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id])->update(['batch_id' => $batch]);
            RowLinks::fill();
            $this->assertSame($batch, (int) DB::table('sales_invoice_items')->where('id', $row->id)->value('batch_id'));

            $user = User::query()->firstOrFail();
            $this->actingAs($user);
            $documents = app(DocumentService::class);
            $return = app(SalesInvoiceController::class)->makeReturn($invoice, $user);
            $line = $documents->rows($return, 'items')->sole();
            $return = $documents->submit($documents->update($return, ['items' => [['id' => $line->id, 'item_id' => $line->item_id, 'qty' => '1']]], $user), $user);

            $this->assertSame(['1.000000', '11000.000'], array_values((array) DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_return', 'voucher_id' => $return->id])
                ->first(['actual_qty', 'stock_value_difference'])), 'Back into stock at the cost it left at');
            $this->assertSame(['11000.000'], DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'account_id')
                ->where(['voucher_type' => 'sales_return', 'voucher_id' => $return->id, 'accounts.account_name' => 'Cost of Goods Sold'])->pluck('credit')->all());
        });
    }

    public function test_imported_stock_movements_get_the_accounts_a_later_recalculation_posts_to(): void
    {
        $this->import()->assertSuccessful();

        $this->tenant()->run(function () {
            $account = fn (string $type, string $name) => DB::table('stock_ledger_entries')->leftJoin('accounts', 'accounts.id', '=', 'stock_ledger_entries.expense_account_id')
                ->where(['voucher_type' => $type, 'voucher_no' => $name])->pluck('accounts.account_name')->all();
            $this->assertSame(['Cost of Goods Sold'], $account('sales_invoice', 'ACC-SINV-2025-00005'), 'Where ERPNext posted its cost');
            $this->assertSame([null, null], $account('stock_entry', 'MAT-STE-2025-00002'), 'A transfer keeps its value in stock');
            $this->assertSame(['Stock Adjustment'], $account('stock_reconciliation', 'MAT-RECO-2025-00001'), 'The count\'s difference account');
            $this->assertNotNull(DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_no' => 'ACC-SINV-2025-00005'])->value('cost_center_id'));

            // An earlier, cheaper receipt lowers the average cost, and the imported sale's cost is corrected in the books.
            $user = User::query()->firstOrFail();
            $this->actingAs($user);
            $documents = app(DocumentService::class);
            $documents->submit($documents->create(DocType::named('stock_entry'), [
                'stock_entry_type' => 'Material Receipt', 'posting_date' => '2025-01-15',
                'items' => [['item_id' => DB::table('items')->where('name', 'MILK')->value('id'), 'qty' => '10', 'basic_rate' => '5000', 'batch_id' => DB::table('batches')->where('batch_no', 'B-001')->value('id'),
                    't_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'Sofia Center - S')->value('id')]],
            ], $user), $user);

            $invoiceId = DB::table('sales_invoices')->where('name', 'ACC-SINV-2025-00005')->value('id');
            $cost = DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'account_id')
                ->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoiceId, 'accounts.account_name' => 'Cost of Goods Sold', 'gl_entries.is_cancelled' => false])->selectRaw('sum(debit) - sum(credit) as b')->value('b');
            $sold = DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoiceId])->value('stock_value_difference');
            $this->assertSame('-32000.000', (string) $sold, 'Average cost: (10 × 5,000 + 10 × 11,000) / 20 = 8,000');
            $this->assertSame('32000.000', (string) $cost, 'ERPNext\'s 44,000 corrected to 4 × 8,000');
            $stock = DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'account_id')->where(['accounts.account_type' => 'Stock', 'gl_entries.is_cancelled' => false])->selectRaw('sum(debit) - sum(credit) as b')->value('b');
            $this->assertSame(0, bccomp((string) $stock, (string) DB::table('stock_ledger_entries')->where('is_cancelled', false)->sum('stock_value_difference'), 3), 'The stock accounts still equal the stock');
        });
    }

    public function test_an_imported_sales_invoice_can_be_cancelled_and_the_books_follow(): void
    {
        $this->import()->assertSuccessful();

        $this->tenant()->run(function () {
            $user = User::query()->firstOrFail();
            $this->actingAs($user);
            $invoice = Document::for(DocType::named('sales_invoice'))->newQuery()->where('name', 'ACC-SINV-2025-00005')->sole();
            $documents = app(DocumentService::class);

            try {
                $documents->cancel($invoice, $user);
                $this->fail('Its payment comes first');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Payments are allocated to this invoice', $e->errors()['docstatus'][0]);
            }

            // As if it had never been paid or returned against (those imported documents stay as they are).
            DB::table('payment_entry_references')->where(['reference_type' => 'sales_invoice', 'reference_id' => $invoice->id])->delete();
            DB::table('sales_returns')->where('return_against_id', $invoice->id)->update(['return_against_id' => null]);
            $documents->cancel($invoice->refresh(), $user);

            $this->assertSame('Cancelled', DB::table('sales_invoices')->where('id', $invoice->id)->value('status'));
            $this->assertFalse(DB::table('gl_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'is_cancelled' => false])->exists(), 'Its entries are reversed');
            $this->assertFalse(DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'is_cancelled' => false])->exists(), 'Its goods are back in stock');
            $stock = DB::table('gl_entries')->join('accounts', 'accounts.id', '=', 'account_id')->where(['accounts.account_type' => 'Stock', 'gl_entries.is_cancelled' => false])->selectRaw('sum(debit) - sum(credit) as b')->value('b');
            $this->assertSame(0, bccomp((string) $stock, (string) DB::table('stock_ledger_entries')->where('is_cancelled', false)->sum('stock_value_difference'), 3), 'Later documents re-costed in the books');
        });
    }

    public function test_running_again_copies_nothing_twice_and_a_difference_is_reported(): void
    {
        $this->import()->assertSuccessful();
        $count = fn () => $this->tenant()->run(fn () => [DB::table('sales_invoices')->count(), DB::table('gl_entries')->count(), DB::table('stock_ledger_entries')->count()]);
        $before = $count();
        $this->import()->expectsOutputToContain('✓ The books match ERPNext')->assertSuccessful();
        $this->assertSame($before, $count());

        DB::connection(ErpNextFixture::CONNECTION)->table('tabBin')->where('warehouse', 'Sofia Center - S')->update(['actual_qty' => '5']);
        $this->import()->expectsOutputToContain('1 differences from ERPNext')->expectsOutputToContain('Stock MILK in Sofia Center - S: ERPNext 5.000000, Zanix 4.000000')->assertSuccessful();
    }

    public function test_running_again_settles_invoices_brought_over_before_with_the_payments_made_since(): void
    {
        $this->import()->assertSuccessful();

        // Later in ERPNext: 20,000 more is received against the sale brought over (it owed 26,000).
        $db = DB::connection(ErpNextFixture::CONNECTION);
        $db->table('tabPayment Entry')->insert(['name' => 'ACC-PAY-2025-00009', 'company' => 'Sofia', 'creation' => '2025-03-20 10:00:00', 'modified' => '2025-03-20 10:00:00', 'docstatus' => 1,
            'payment_type' => 'Receive', 'party_type' => 'Customer', 'party' => 'CUST-0002', 'posting_date' => '2025-03-20', 'paid_from' => 'Debtors - S', 'paid_to' => 'Cash - S',
            'paid_amount' => '20000', 'received_amount' => '20000', 'base_paid_amount' => '20000', 'base_received_amount' => '20000', 'mode_of_payment' => 'Cash',
            'total_allocated_amount' => '20000', 'unallocated_amount' => '0', 'source_exchange_rate' => '1', 'target_exchange_rate' => '1', 'paid_from_account_currency' => 'IQD',
            'paid_to_account_currency' => 'IQD', 'reference_no' => null, 'reference_date' => null, 'difference_amount' => '0', 'remarks' => null]);
        $db->table('tabPayment Entry Reference')->insert(['parent' => 'ACC-PAY-2025-00009', 'idx' => 1, 'reference_doctype' => 'Sales Invoice', 'reference_name' => 'ACC-SINV-2025-00005',
            'allocated_amount' => '20000', 'outstanding_amount' => '26000', 'exchange_rate' => '1']);
        foreach ([['Cash - S', '20000', '0', null, null], ['Debtors - S', '0', '20000', 'Customer', 'CUST-0002']] as $n => $l) {
            $db->table('tabGL Entry')->insert(['name' => 'GL-NEW-'.$n, 'company' => 'Sofia', 'is_cancelled' => 0, 'posting_date' => '2025-03-20', 'creation' => '2025-03-20 10:00:00',
                'voucher_type' => 'Payment Entry', 'voucher_no' => 'ACC-PAY-2025-00009', 'fiscal_year' => '2025', 'account' => $l[0], 'cost_center' => 'Main - S', 'debit' => $l[1], 'credit' => $l[2],
                'account_currency' => 'IQD', 'debit_in_account_currency' => $l[1], 'credit_in_account_currency' => $l[2], 'remarks' => null, 'party_type' => $l[3], 'party' => $l[4]]);
        }
        $db->table('tabSales Invoice')->where('name', 'ACC-SINV-2025-00005')->update(['outstanding_amount' => '6000']);

        $this->import()->expectsOutputToContain('✓ The books match ERPNext')->assertSuccessful();

        $this->tenant()->run(function () {
            $invoice = DB::table('sales_invoices')->where('name', 'ACC-SINV-2025-00005')->first();
            $this->assertSame(['6000.000', 'Partly Paid'], [(string) $invoice->outstanding_amount, $invoice->status], 'As ERPNext has it now');
            $this->assertSame(['0.000', '6000.000'], DB::table('payment_schedules')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->id])->orderBy('idx')->pluck('outstanding')->map(fn ($v) => (string) $v)->all());
        });

        $this->import()->assertSuccessful();
        $this->assertSame('6000.000', (string) $this->tenant()->run(fn () => DB::table('sales_invoices')->where('name', 'ACC-SINV-2025-00005')->value('outstanding_amount')), 'Not settled twice');
    }

    private function import()
    {
        return $this->artisan('zanix:erpnext:import', ['subdomain' => 'sofia', '--connection' => ErpNextFixture::CONNECTION,
            '--admin-name' => 'Sofia Admin', '--admin-email' => 'admin@sofia.test', '--admin-password' => 'a-long-password-1']);
    }

    private function tenant(): Tenant
    {
        return Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', 'sofia'))->firstOrFail();
    }
}
