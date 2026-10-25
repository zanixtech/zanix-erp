<?php

namespace App\Selling\Controllers;

use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Facades\DB;

/**
 * Sales Invoice (spec §6.3): the sale and what the customer owes. With
 * "Update Stock" it also takes the goods out of stock and posts their cost
 * (a bundle takes its components); otherwise a Delivery Note does that.
 */
class SalesInvoiceController extends InvoiceController
{
    protected function kind(): string
    {
        return 'sales';
    }

    protected function partyField(): string
    {
        return 'customer_id';
    }

    protected function partyType(): string
    {
        return 'customer';
    }

    protected function accountField(): string
    {
        return 'income_account_id';
    }

    protected function post(Document $invoice, Company $company): void
    {
        $rows = $this->documents->rows($invoice, 'items')->values();
        $date = $invoice->posting_date->toDateString();
        $lines = [];
        $receivable = '0';

        foreach ($rows as $row) {
            $amount = $this->base((string) $row->net_amount, $invoice);
            $receivable = bcadd($receivable, $amount, 3);
            $lines[] = ['account_id' => (int) $row->income_account_id, 'debit' => '0', 'credit' => $amount, 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
        }
        foreach ($this->documents->rows($invoice, 'taxes') as $tax) {
            $amount = $this->base((string) $tax->tax_amount, $invoice);
            $receivable = bcadd($receivable, $amount, 3);
            $lines[] = ['account_id' => (int) $tax->account_id, 'debit' => '0', 'credit' => $amount, 'cost_center_id' => $invoice->cost_center_id, 'remarks' => $tax->description];
        }
        array_unshift($lines, ['account_id' => (int) $company->default_receivable_account_id, 'debit' => $receivable, 'credit' => '0',
            'party_type' => 'customer', 'party_id' => (int) $invoice->customer_id, 'cost_center_id' => $invoice->cost_center_id]);

        if ($invoice->update_stock) {
            $lines = [...$lines, ...$this->deliver($invoice, $company, $rows, $date)];
        }

        $this->ledger->post($invoice, $company->id, $date, array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
        DB::table('sales_invoices')->where('id', $invoice->getKey())->update(['base_grand_total' => $receivable]);
    }

    /** Stock out (bundles: their components) and the cost of what was sold. */
    private function deliver(Document $invoice, Company $company, $rows, string $date): array
    {
        $moves = [];
        foreach ($rows as $row) {
            $item = DB::table('items')->find($row->item_id);
            $bundle = DB::table('product_bundles')->where(['item_id' => $item->id, 'is_enabled' => true])->value('id');
            $parts = $bundle
                ? DB::table('product_bundle_items')->where(['parent_type' => 'product_bundle', 'parent_id' => $bundle])->get()->map(fn ($c) => [(int) $c->item_id, bcmul((string) $row->stock_qty, (string) $c->qty, 6), null])->all()
                : ($item->is_stock_item ? [[(int) $item->id, (string) $row->stock_qty, $row->batch_id]] : []);
            foreach ($parts as [$itemId, $qty, $batch]) {
                $moves[] = ['item_id' => $itemId, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => bcmul($qty, '-1', 6), 'batch_id' => $batch,
                    'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) $company->default_cogs_account_id, 'cost_center_id' => $row->cost_center_id];
            }
        }
        if (! $moves) {
            return [];
        }

        $values = $this->stock->post($invoice, $company->id, $date, $moves);
        $this->recordBatchesAndSerials($invoice);

        $lines = [];
        foreach ($moves as $i => $move) {
            $cost = ltrim($values[$i], '-');
            if (bccomp($cost, '0', 3) === 0) {
                continue;
            }
            $lines[] = ['account_id' => (int) $company->default_cogs_account_id, 'debit' => $cost, 'credit' => '0', 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
            $lines[] = ['account_id' => (int) $company->default_inventory_account_id, 'debit' => '0', 'credit' => $cost, 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
        }

        return $lines;
    }
}
