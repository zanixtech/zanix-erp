<?php

namespace Tests\Feature\Metadata;

use App\Metadata\CustomFieldManager;
use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use Illuminate\Validation\ValidationException;

class DocumentLifecycleTest extends MetadataTestCase
{
    private DocType $orders;

    private DocumentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
        $this->service = app(DocumentService::class);
        TestOrderController::$calls = [];
    }

    public function test_child_rows_are_saved_in_order_and_computed_by_the_controller(): void
    {
        $order = $this->order([['item_name' => 'Fridge', 'qty' => '2', 'rate' => '600000'], ['item_name' => 'Fan', 'qty' => '1', 'rate' => '45000.5']]);

        $rows = $this->service->rows($order, 'items');
        $this->assertSame(['Fridge', 'Fan'], $rows->pluck('item_name')->all());
        $this->assertSame([1, 2], $rows->pluck('idx')->all());
        $this->assertSame(['1200000.000', '45000.500'], $rows->pluck('amount')->all());
        $this->assertSame('1245000.500', $order->amount, 'The controller totals the rows');
        $this->assertSame(DocStatus::Draft, $order->docstatus);
    }

    public function test_editing_rows_keeps_existing_rows_and_removes_dropped_ones(): void
    {
        $order = $this->order([['item_name' => 'A', 'qty' => '1', 'rate' => '1'], ['item_name' => 'B', 'qty' => '1', 'rate' => '1']]);
        [$a, $b] = $this->service->rows($order, 'items')->all();

        $order = $this->service->update($order, ['items' => [
            ['id' => $b->id, 'item_name' => 'B', 'qty' => '3', 'rate' => '10'],
            ['item_name' => 'C', 'qty' => '1', 'rate' => '5'],
        ]]);

        $rows = $this->service->rows($order, 'items');
        $this->assertSame(['B', 'C'], $rows->pluck('item_name')->all());
        $this->assertSame($b->id, $rows->first()->id, 'Existing rows keep their id');
        $this->assertFalse(Document::for(DocType::named('test_order_item'))->newQuery()->whereKey($a->id)->exists());
        $this->assertSame('35.000', $order->amount);
    }

    public function test_row_errors_name_the_row_and_the_table(): void
    {
        try {
            $this->order([['item_name' => 'A', 'qty' => '1', 'rate' => '1'], ['item_name' => '', 'qty' => 'two', 'rate' => '1']]);
            $this->fail('Expected validation errors.');
        } catch (ValidationException $e) {
            $this->assertSame('Item Name in row 2 of Items is required. Enter a value for it.', $e->errors()['items.1.item_name'][0]);
            $this->assertSame('Qty in row 2 of Items must be a number, for example 1500 or 1500.250.', $e->errors()['items.1.qty'][0]);
        }
    }

    public function test_a_required_table_needs_a_row(): void
    {
        app(CustomFieldManager::class)->update($this->orders->field('items'), ['is_required' => true]);

        try {
            $this->service->create(DocType::named('test_order'), ['customer_name' => 'A', 'amount' => '1', 'items' => []], $this->admin);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('Items needs at least one row. Click "Add row".', $e->errors()['items'][0]);
        }
    }

    public function test_submitting_locks_the_document_and_runs_the_controller(): void
    {
        $order = $this->service->submit($this->order());

        $this->assertSame(DocStatus::Submitted, $order->docstatus);
        $this->assertSame(['beforeSubmit', 'onSubmit'], TestOrderController::$calls);

        $this->assertRefused(fn () => $this->service->update($order, ['notes' => 'x']),
            'Test Order ORD-0001 is submitted, so it can\'t be changed. To correct it, cancel it and then amend it.');
        $this->assertRefused(fn () => $this->service->delete($order),
            'Test Order ORD-0001 is submitted, so it can\'t be deleted. Cancel it instead; cancelling reverses its entries.');
        $this->assertRefused(fn () => $this->service->submit($order), 'Test Order ORD-0001 is already submitted.');
    }

    public function test_the_controller_can_stop_a_submit_and_nothing_changes(): void
    {
        $order = $this->order(customer: 'Blocked customer');

        $this->assertRefused(fn () => $this->service->submit($order), 'Blocked customer is over their credit limit.', 'customer_name');
        $this->assertSame(DocStatus::Draft, $order->fresh()->docstatus);
    }

    public function test_cancelling_keeps_the_document_and_runs_the_reversal(): void
    {
        $order = $this->service->cancel($this->service->submit($this->order()));

        $this->assertSame(DocStatus::Cancelled, $order->docstatus);
        $this->assertSame(['beforeSubmit', 'onSubmit', 'beforeCancel', 'onCancel'], TestOrderController::$calls);
        $this->assertRefused(fn () => $this->service->delete($order),
            'Test Order ORD-0001 is cancelled. Cancelled documents are kept for the record and can\'t be deleted.');
        $this->assertRefused(fn () => $this->service->cancel($this->order()),
            'Test Order ORD-0002 is draft. Only submitted documents can be cancelled.');
    }

    public function test_amending_copies_a_cancelled_document_into_a_numbered_draft(): void
    {
        $original = $this->order([['item_name' => 'Fridge', 'qty' => '1', 'rate' => '600000']]);
        $this->service->cancel($this->service->submit($original));

        $first = $this->service->amend($original->fresh());
        $this->assertSame('ORD-0001-1', $first->name);
        $this->assertSame(DocStatus::Draft, $first->docstatus);
        $this->assertSame($original->id, $first->amended_from);
        $this->assertSame('Jaff Home', $first->customer_name);
        $this->assertSame(['Fridge'], $this->service->rows($first, 'items')->pluck('item_name')->all());
        $this->assertCount(1, $this->service->rows($original, 'items'), 'The original keeps its rows');

        $this->service->cancel($this->service->submit($first));
        $this->assertSame('ORD-0001-2', $this->service->amend($first->fresh())->name);

        $this->assertRefused(fn () => $this->service->amend($this->order()), 'Only cancelled documents can be amended. Cancel ORD-0002 first.');
    }

    public function test_drafts_are_deleted_with_their_rows(): void
    {
        $order = $this->order([['item_name' => 'A', 'qty' => '1', 'rate' => '1']]);

        $this->service->delete($order);

        $this->assertFalse(Document::for($this->orders)->newQuery()->whereKey($order->id)->exists());
        $this->assertSame(0, Document::for(DocType::named('test_order_item'))->newQuery()->count());
    }

    public function test_records_in_use_explain_why_they_cannot_be_deleted(): void
    {
        $iqd = Document::for(DocType::named('currency'))->newQuery()->where('code', 'IQD')->firstOrFail();

        $this->assertRefused(fn () => $this->service->delete($iqd),
            'Currency IQD is used by other records, so it can\'t be deleted. Remove those references first, or keep it.', 'id');
        $this->assertTrue($iqd->newQuery()->whereKey($iqd->id)->exists());
    }

    private function order(array $items = [], string $customer = 'Jaff Home'): Document
    {
        return $this->service->create($this->orders, ['customer_name' => $customer, 'amount' => '100', 'items' => $items], $this->admin);
    }

    private function assertRefused(callable $call, string $message, string $key = 'docstatus'): void
    {
        try {
            $call();
            $this->fail("Expected: {$message}");
        } catch (ValidationException $e) {
            $this->assertSame($message, $e->errors()[$key][0] ?? null, json_encode($e->errors()));
        }
    }
}
