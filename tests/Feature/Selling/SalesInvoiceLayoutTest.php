<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition;
use Tests\Feature\Metadata\MetadataTestCase;

/** The sales invoice form laid out as on NLD's field app. */
class SalesInvoiceLayoutTest extends MetadataTestCase
{
    public function test_the_invoice_starts_with_the_customer_dates_warehouse_and_price_list_in_four_columns(): void
    {
        $layout = $this->layout('sales_invoice');
        $this->assertSame(['Details', 'More'], array_column($layout, 'label'));

        $main = array_map(fn (array $section) => [$section['label'], $this->names($section)], $layout[0]['sections']);
        $this->assertSame(['Invoice Details', [['company_id', 'posting_date'], ['customer_id', 'due_date'], ['territory_id', 'set_warehouse_id'], ['sales_person_id', 'price_list_id']]], $main[0]);
        $this->assertSame(['', [['update_stock'], ['paid_now_method_id'], ['paid_now_account_id'], ['paid_now_amount', 'deposit_amount']]], $main[1], 'The stock switch and the payment carry on the details, with no heading of their own');
        $this->assertSame(['Items', [['items']]], $main[2]);
        $this->assertSame(['Totals', [['total', 'additional_discount_percentage', 'discount_amount', 'discount_account_id', 'receivable_account_id'],
            ['net_total', 'total_taxes', 'grand_total'], ['outstanding_amount']]], $main[3], 'The totals box under the items, the discount in it');
        $this->assertSame(['Remarks', [['remarks']]], $main[4]);
        $this->assertSame(['Manager Approval', [['approval_pin'], ['approved_by']]], $main[5], 'The PIN stays in sight');

        // Every section with fields (not only tables) has them side by side.
        foreach ($layout as $tab) {
            foreach ($tab['sections'] as $section) {
                $tables = collect($section['columns'])->flatten(1)->every(fn (array $field) => $field['type'] === 'table');
                $alone = in_array($section['label'], ['Remarks'], true); // one field, the width of the form
                $this->assertTrue($tables || $alone || count($section['columns']) > 1, ($section['label'] ?? $tab['label']).' is in columns');
            }
        }

        $more = collect($layout[1]['sections'])->flatMap(fn (array $section) => collect($section['columns'])->flatten(1))->pluck('name')->all();
        foreach (['currency_id', 'tax_template_id', 'taxes', 'commission_rate', 'redeem_points', 'referral_code', 'instalment_count', 'payment_schedule'] as $field) {
            $this->assertContains($field, $more);
        }
    }

    public function test_every_field_of_the_invoice_has_its_place(): void
    {
        $fields = app(DocTypeRegistry::class)->all()['sales_invoice']->getFields();
        $this->assertSame('advances', end($fields)->fieldname, 'Nothing left over at the end of "More"');
        $names = array_map(fn (FieldDefinition $field) => $field->fieldname, $fields);
        $this->assertSame($names, array_unique($names), 'Each field once');
    }

    public function test_the_free_tick_waits_in_the_rows_panel_on_sales_invoices(): void
    {
        $items = fn (string $doctype) => collect($this->layout($doctype))->flatMap(fn (array $tab) => collect($tab['sections'])->flatMap(fn (array $section) => collect($section['columns'])->flatten(1)))
            ->firstWhere('name', 'items');

        $this->assertNotContains('is_free_item', array_column($items('sales_invoice')['columns'], 'name'));
        $this->assertContains('is_free_item', array_column($items('sales_invoice')['rowFields'], 'name'));
        $this->assertContains('is_free_item', array_column($items('purchase_invoice')['columns'], 'name'));
    }

    public function test_the_purchase_invoice_keeps_its_layout(): void
    {
        $layout = $this->layout('purchase_invoice');
        $this->assertCount(1, $layout);
        $this->assertSame('supplier_id', $this->names($layout[0]['sections'][0])[0][0]);
    }

    /** @return list<array<string, mixed>> */
    private function layout(string $doctype): array
    {
        return $this->withoutVite()->get("http://acme.zanix.test/next/d/{$doctype}/new")->assertOk()->inertiaProps('layout');
    }

    /** @return list<list<string>> */
    private function names(array $section): array
    {
        return array_map(fn (array $column) => array_column($column, 'name'), $section['columns']);
    }
}
