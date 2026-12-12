<?php

namespace Tests\Feature\Audit;

use App\Audit\Activity;
use App\Audit\ActivityPresenter;
use App\Audit\AuditTrail;
use App\Metadata\CustomFieldManager;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Models\NamingSeries;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class AuditTrailTest extends MetadataTestCase
{
    private DocType $orders;

    private DocumentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
        $this->service = app(DocumentService::class);
    }

    public function test_every_step_of_a_document_is_logged_with_who_did_it(): void
    {
        $order = $this->service->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '100'], $this->admin);
        $this->service->submit($order, $this->admin);
        $this->service->cancel($order->fresh(), $this->admin);
        $copy = $this->service->amend($order->fresh(), $this->admin);

        $this->assertSame(['cancelled', 'submitted', 'created'], $this->actions($order));
        $this->assertSame(['amended'], $this->actions($copy));
        $this->assertSame(['from' => 'ORD-0001', 'from_id' => $order->id], $this->log($copy)->first()->details);
        $this->assertSame($this->admin->id, $this->log($order)->first()->user_id);
    }

    public function test_changes_are_logged_field_by_field_with_readable_values(): void
    {
        $order = $this->service->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '100', 'notes' => 'Old note'], $this->admin);

        $this->service->update($order, ['status' => 'Paid', 'amount' => '120.5', 'is_paid' => true, 'notes' => null], $this->admin);

        $this->assertEquals([
            ['field' => 'status', 'label' => 'Status', 'old' => 'Draft', 'new' => 'Paid'],
            ['field' => 'amount', 'label' => 'Amount', 'old' => '100', 'new' => '120.5'],
            ['field' => 'is_paid', 'label' => 'Is Paid', 'old' => 'No', 'new' => 'Yes'],
            ['field' => 'notes', 'label' => 'Notes', 'old' => 'Old note', 'new' => null],
        ], $this->log($order)->first()->details['fields']);
    }

    public function test_saving_without_changes_logs_nothing(): void
    {
        $order = $this->service->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '100'], $this->admin);

        $this->service->update($order, ['customer_name' => 'Jaff Home'], $this->admin);

        $this->assertSame(['created'], $this->actions($order));
    }

    public function test_links_are_logged_by_name_and_custom_fields_are_included(): void
    {
        $other = $this->service->create(DocType::named('company'), ['name' => 'Second Co', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('USD')]);
        app(CustomFieldManager::class)->add($this->orders, ['label' => 'Delivery phone', 'fieldtype' => 'phone']);
        $orders = DocType::named('test_order');
        $order = $this->service->create($orders, ['customer_name' => 'Jaff Home', 'amount' => '100'], $this->admin);

        $this->service->update($order, ['company_id' => $other->id, 'custom_delivery_phone' => '07501234567'], $this->admin);

        $fields = collect($this->log($order)->first()->details['fields'])->keyBy('field');
        $this->assertEquals(['old' => 'Acme Trading', 'new' => 'Second Co'], array_intersect_key($fields['company_id'], ['old' => 1, 'new' => 1]));
        $this->assertSame('07501234567', $fields['custom_delivery_phone']['new']);
    }

    public function test_line_changes_are_logged(): void
    {
        $order = $this->service->create($this->orders, ['customer_name' => 'A', 'items' => [
            ['item_name' => 'Fridge', 'qty' => '1', 'rate' => '600000'],
            ['item_name' => 'Fan', 'qty' => '1', 'rate' => '45000'],
        ]], $this->admin);
        [$fridge, $fan] = $this->service->rows($order, 'items')->all();

        $this->service->update($order, ['items' => [
            ['id' => $fan->id, 'item_name' => 'Fan', 'qty' => '3', 'rate' => '45000'],
            ['item_name' => 'Heater', 'qty' => '1', 'rate' => '90000'],
        ]], $this->admin);

        $log = $this->log($order)->first()->details;
        $this->assertSame(['Heater'], $log['rows']['items']['added']);
        $this->assertSame(['Fridge'], $log['rows']['items']['removed']);
        $this->assertEquals([['row' => 1, 'title' => 'Fan', 'fields' => [
            ['field' => 'qty', 'label' => 'Qty', 'old' => '1', 'new' => '3'],
            ['field' => 'amount', 'label' => 'Amount', 'old' => '45000', 'new' => '135000'],
        ]]], $log['rows']['items']['changed']);
        $this->assertContains('amount', array_column($log['fields'], 'field'), 'The new total is logged too');
    }

    public function test_activities_read_as_sentences(): void
    {
        $order = $this->service->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '100'], $this->admin);
        $this->service->update($order, ['status' => 'Paid', 'notes' => 'Call first'], $this->admin);
        app(AuditTrail::class)->record($order, Activity::Printed, $this->admin, ['format' => 'Standard', 'language' => 'العربية']);
        app(AuditTrail::class)->record($order, Activity::Emailed, null, ['to' => 'shop@jaff.example']);

        $presenter = app(ActivityPresenter::class);
        [$emailed, $printed, $updated, $created] = $this->log($order)->all();

        $this->assertSame(['Acme Admin created this'], $presenter->lines($created));
        $this->assertSame(['Acme Admin changed', 'Status from “Draft” to “Paid”', 'Notes set to “Call first”'], $presenter->lines($updated));
        $this->assertSame(['Acme Admin printed this (Standard, العربية)'], $presenter->lines($printed));
        $this->assertSame(['Zanix emailed this to shop@jaff.example'], $presenter->lines($emailed));
    }

    public function test_the_activity_log_is_shown_at_the_bottom_of_the_document(): void
    {
        $order = $this->service->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '100'], $this->admin);

        $this->withoutVite();
        $url = 'http://acme.zanix.test/next/d/test_order/'.$order->id;

        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('extras.activity.items.0.lines', ['Acme Admin created this'])->etc());

        $values = $this->get($url)->inertiaProps('values');
        $this->from($url)->put($url, ['values' => ['status' => 'Paid'] + $values])->assertRedirect($url)->assertSessionHasNoErrors();

        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('extras.activity.items.0.lines', ['Acme Admin changed', 'Status from “Draft” to “Paid”'])
            ->where('extras.activity.items.1.lines', ['Acme Admin created this'])->etc());
    }

    public function test_deleting_a_draft_keeps_its_log(): void
    {
        $order = $this->service->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '100'], $this->admin);

        $this->service->delete($order, $this->admin);

        $this->assertSame(['deleted', 'created'], DocumentActivity::query()->where('document_id', $order->id)->orderByDesc('id')->pluck('action')->all());
    }

    /** @return list<string> */
    private function actions(Document $document): array
    {
        return $this->log($document)->pluck('action')->all();
    }

    private function log(Document $document)
    {
        return app(AuditTrail::class)->for($document);
    }
}
