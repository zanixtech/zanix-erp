<?php

namespace Tests\Feature\Selling;

use App\Api\DocumentSerializer;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Notices\NoticeDisplay;
use App\Permissions\RoleManager;
use App\Permissions\SecurityLog;
use App\Permissions\UserManager;
use App\Selling\Controllers\SalesInvoiceController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class SellingControlsTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    private DocumentService $documents;

    private User $cashier;

    private User $manager;

    private int $customer;

    private int $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $roles = app(RoleManager::class);

        $cashierRole = $roles->create('Cashier');
        $selling = collect(['sales_invoice', 'sales_return', 'sales_order', 'quotation', 'customer', 'item'])
            ->mapWithKeys(fn ($t) => [DocType::named($t)->id => ['read', 'write', 'create', 'submit']])->all();
        $roles->setPermissions($cashierRole, $selling);
        $roles->setControls($cashierRole, '10', false);
        $managerRole = $roles->create('Shop Manager');
        $roles->setPermissions($managerRole, $selling);
        $roles->setControls($managerRole, null, true);

        $users = app(UserManager::class);
        $this->cashier = $users->create(['name' => 'Cashier', 'email' => 'cashier@acme.test', 'password' => 'secret-secret-1']);
        $this->cashier->roles()->attach($cashierRole);
        $this->manager = $users->create(['name' => 'Manager Hawre', 'email' => 'manager@acme.test', 'password' => 'secret-secret-1']);
        $this->manager->roles()->attach($managerRole);
        $this->manager->forceFill(['approval_pin' => Hash::make('4321')])->save();

        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id'),
            'credit_limits' => [['company_id' => $this->company->id, 'credit_limit' => '500000']]], $this->admin)->id;
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->service, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '100000'], $this->admin);
        $this->actingAs($this->cashier);
    }

    public function test_a_discount_above_the_role_limit_needs_a_manager_pin_and_is_logged(): void
    {
        $invoice = $this->draft([['item_id' => $this->service, 'qty' => '1', 'discount_percentage' => '15']]);

        $this->assertRefusedOnSubmit($invoice, 'Row 1: a 15% discount is more than your 10% limit.');

        try {
            $this->documents->update($invoice->refresh(), ['approval_pin' => '0000'], $this->cashier);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('That approval PIN doesn\'t belong to a manager. Check it and type it again.', $e->errors()['approval_pin'][0]);
        }

        $invoice = $this->documents->update($invoice->refresh(), ['approval_pin' => '4321'], $this->cashier);
        $this->assertSame(['Manager Hawre', null], [$invoice->approved_by, $invoice->approval_pin], 'The approver is kept; the PIN never is');
        $this->documents->submit($invoice, $this->cashier);

        $event = SecurityEvent::query()->where('event', SecurityLog::OVERRIDE_APPROVED)->sole();
        $this->assertSame('Manager Hawre', $event->details['approved_by']);
        $this->assertSame((int) $this->cashier->id, (int) $event->user_id);
    }

    public function test_a_lower_price_counts_as_a_discount_and_small_ones_pass(): void
    {
        $this->assertRefusedOnSubmit($this->draft([['item_id' => $this->service, 'qty' => '1', 'rate' => '80000']]), 'Row 1: a 20% discount is more than your 10% limit.');

        $this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '1', 'discount_percentage' => '10']]), $this->cashier);
        $this->assertSame(0, SecurityEvent::query()->where('event', SecurityLog::OVERRIDE_APPROVED)->count());
    }

    public function test_going_over_the_credit_limit_needs_approval(): void
    {
        $this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '4']]), $this->cashier); // owes 400,000 of 500,000

        $this->assertRefusedOnSubmit($this->draft([['item_id' => $this->service, 'qty' => '2']]), 'The customer would owe 600,000 IQD, over their credit limit of 500,000.');
    }

    public function test_a_sales_order_needs_a_manager_pin_for_a_big_discount(): void
    {
        $order = $this->draft([['item_id' => $this->service, 'qty' => '1', 'discount_percentage' => '15']], 'sales_order');

        $this->assertRefusedOnSubmit($order, 'Row 1: a 15% discount is more than your 10% limit.');

        $order = $this->documents->update($order->refresh(), ['approval_pin' => '4321'], $this->cashier);
        $this->assertSame(['Manager Hawre', null], [$order->approved_by, $order->approval_pin]);
        $this->assertSame(1, $this->documents->submit($order, $this->cashier)->docstatus->value);
    }

    public function test_a_sales_order_over_the_credit_limit_needs_approval(): void
    {
        $this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '4']]), $this->cashier); // owes 400,000 of 500,000

        $this->assertRefusedOnSubmit($this->draft([['item_id' => $this->service, 'qty' => '2']], 'sales_order'), 'over their credit limit of 500,000');
    }

    public function test_a_quotation_needs_a_manager_pin_for_a_big_discount(): void
    {
        $this->assertRefusedOnSubmit($this->draft([['item_id' => $this->service, 'qty' => '1', 'discount_percentage' => '15']], 'quotation'), 'Row 1: a 15% discount is more than your 10% limit.');
    }

    public function test_the_api_keeps_a_documents_own_status(): void
    {
        $serializer = app(DocumentSerializer::class);
        $invoice = $serializer->document($this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '1']]), $this->cashier)->refresh());
        $order = $serializer->document($this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '1']], 'sales_order'), $this->cashier)->refresh());

        $this->assertSame([1, 'Unpaid'], [$invoice['docstatus'], $invoice['status']]);
        $this->assertSame([1, 'To Bill'], [$order['docstatus'], $order['status']], 'A service has nothing to deliver');
    }

    public function test_a_refund_needs_approval(): void
    {
        $invoice = $this->paid($this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '1']]), $this->cashier));
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->cashier);
        $return = $this->documents->update($return, ['refund_mode' => 'Refund', 'payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')], $this->cashier);

        $this->assertRefusedOnSubmit($return, 'A refund of 100,000 is paid back.');

        $return = $this->documents->update($return->refresh(), ['approval_pin' => '4321'], $this->cashier);
        $this->documents->submit($return, $this->cashier);
        $this->assertSame('Submitted', $return->refresh()->status);
    }

    public function test_returning_an_unpaid_sale_pays_nothing_back_so_needs_no_approval(): void
    {
        $invoice = $this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '1']]), $this->cashier);
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->cashier);
        $return = $this->documents->update($return, ['refund_mode' => 'Refund', 'payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')], $this->cashier);

        $this->documents->submit($return, $this->cashier);
        $this->assertSame(['Submitted', '0.000'], [$return->refresh()->status, (string) $invoice->refresh()->outstanding_amount]);
    }

    public function test_a_manager_approves_their_own_refund(): void
    {
        $invoice = $this->paid($this->documents->submit($this->draft([['item_id' => $this->service, 'qty' => '1']]), $this->cashier));
        $return = app(SalesInvoiceController::class)->makeReturn($invoice, $this->manager);
        $return = $this->documents->update($return, ['refund_mode' => 'Refund', 'payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')], $this->manager);

        $this->actingAs($this->manager);
        $this->documents->submit($return, $this->manager);

        $this->assertSame('Submitted', $return->refresh()->status);
        $this->assertSame('Manager Hawre', SecurityEvent::query()->where('event', SecurityLog::OVERRIDE_APPROVED)->latest('id')->first()->details['approved_by']);
    }

    public function test_managers_set_their_pin_and_others_cannot(): void
    {
        $this->get(self::APP.'/next/approval-pin')->assertForbidden(); // a cashier has no approval PIN page
        $this->post(self::APP.'/next/approval-pin', ['password' => 'secret-secret-1', 'pin' => '1234', 'pin_confirmation' => '1234'])->assertForbidden();

        $this->flushSession();
        $this->actingAs($this->manager);
        $this->withoutVite()->get(self::APP.'/next/approval-pin')->assertOk();
        $this->post(self::APP.'/next/approval-pin', ['password' => 'wrong-password', 'pin' => '1234', 'pin_confirmation' => '1234'])->assertSessionHasErrors('password');
        $this->post(self::APP.'/next/approval-pin', ['password' => 'secret-secret-1', 'pin' => '2468', 'pin_confirmation' => '2468'])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('2468', $this->manager->refresh()->approval_pin));
    }

    public function test_selling_below_cost_warns(): void
    {
        $this->actingAs($this->admin);
        $fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Fan', 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $main = DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $fan, 'qty' => '1', 'basic_rate' => '40000', 't_warehouse_id' => $main]]], $this->admin), $this->admin);

        $this->flushSession();
        $this->post(self::APP.'/next/d/sales_invoice', ['values' => ['customer_id' => $this->customer, 'set_warehouse_id' => $main, 'items' => [['item_id' => $fan, 'qty' => '1', 'rate' => '35000']]]])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertContains('Selling below cost', array_column(session(NoticeDisplay::SESSION_KEY, []), 'title'));
    }

    /** Paid in cash: a refund pays back only what was paid (an unpaid sale just owes less). */
    private function paid(Document $invoice): Document
    {
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['customer_id' => $this->customer,
            'lines' => [['payment_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id'), 'amount' => (string) $invoice->refresh()->outstanding_amount]],
            'references' => [['reference_name' => $invoice->name]]], $this->admin), $this->admin);

        return $invoice->refresh();
    }

    private function draft(array $items, string $type = 'sales_invoice'): Document
    {
        return $this->documents->create(DocType::named($type), ['customer_id' => $this->customer, 'items' => $items], $this->cashier);
    }

    private function assertRefusedOnSubmit(Document $document, string $contains): void
    {
        try {
            $this->documents->submit($document->refresh(), $this->cashier);
            $this->fail('Expected approval to be required');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, $e->errors()['approval_pin'][0]);
            $this->assertStringContainsString('Ask a manager to type their approval PIN', $e->errors()['approval_pin'][0]);
        }
    }
}
