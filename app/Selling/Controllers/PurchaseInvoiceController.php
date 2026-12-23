<?php

namespace App\Selling\Controllers;

use App\Accounting\Taxes\TaxCalculator;
use App\Models\Company;
use App\Models\Document;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;

/**
 * Purchase Invoice (spec §6.3): what the company owes the supplier, less any
 * withholding tax (spec §6.1). With "Update Stock" it also adds the goods to
 * stock at their net cost; otherwise a Purchase Receipt does that.
 */
class PurchaseInvoiceController extends InvoiceController
{
    protected function kind(): string
    {
        return 'purchase';
    }

    protected function partyField(): string
    {
        return 'supplier_id';
    }

    protected function partyType(): string
    {
        return 'supplier';
    }

    protected function accountField(): string
    {
        return 'expense_account_id';
    }

    protected function postsPayable(): bool
    {
        return true;
    }

    /** A line received with a Purchase Receipt, or ordered from a company that receives with receipts, waits on "received not billed". */
    private function viaReceipt(array|object $row, array|Document $invoice, Company $company): bool
    {
        $get = fn ($source, string $key) => is_array($source) ? ($source[$key] ?? null) : $source->{$key};
        if (filled($get($row, 'pr_detail_id'))) {
            return true;
        }
        $item = DB::table('items')->find($get($row, 'item_id'));

        return filled($get($row, 'po_detail_id')) && $company->uses_purchase_receipts && ! $get($invoice, 'update_stock') && $item?->is_stock_item;
    }

    public function prepare(array $data): array
    {
        $data = parent::prepare($data);
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        foreach ($data['items'] ?? [] as $i => $row) {
            if ($company && $this->viaReceipt($row, $data, $company)) {
                $data['items'][$i]['expense_account_id'] = $company->stock_received_not_billed_account_id;
            }
        }

        return $data;
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        return parent::documentErrors($data, $existing) + SellingChain::linkErrors($data, ['po_detail_id' => ['purchase_order_items', 'purchase_orders'], 'pr_detail_id' => ['purchase_receipt_items', 'purchase_receipts']]);
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        if (filled($row['pr_detail_id'] ?? null) && ! empty($data['update_stock'])) {
            return ["items.{$i}.item_id" => __('Row :n: these goods already entered stock with their receipt. Untick "Update Stock".', ['n' => $n])];
        }
        if ($this->viaReceipt($row, $data, $company)) {
            return $company->stock_received_not_billed_account_id ? [] : ["items.{$i}.expense_account_id" => __('Set the company\'s "received not billed" account (Setup → Company) first.')];
        }

        return parent::rowErrors($i, $n, $item, $row, $data, $company);
    }

    public function onSubmit(Document $document): void
    {
        parent::onSubmit($document);
        app(SellingChain::class)->apply($document, 1, self::TARGETS);
        if ($document->update_stock) {
            app(SellingChain::class)->apply($document, 1, ['po_detail_id' => ['purchase_order_items', 'received_qty', 'purchase_order']]);
        }
    }

    public function onCancel(Document $document): void
    {
        parent::onCancel($document);
        app(SellingChain::class)->apply($document, -1, self::TARGETS);
        if ($document->update_stock) {
            app(SellingChain::class)->apply($document, -1, ['po_detail_id' => ['purchase_order_items', 'received_qty', 'purchase_order']]);
        }
    }

    private const TARGETS = [
        'po_detail_id' => ['purchase_order_items', 'billed_qty', 'purchase_order'],
        'pr_detail_id' => ['purchase_receipt_items', 'billed_qty', 'purchase_receipt'],
    ];

    protected function post(Document $invoice, Company $company): void
    {
        $rows = $this->documents->rows($invoice, 'items')->values();
        $date = $invoice->posting_date->toDateString();
        $lines = [];
        $total = '0';

        // Goods into stock at their net cost (in the company's currency).
        $moves = [];
        $values = [];
        if ($invoice->update_stock) {
            foreach ($rows as $r => $row) {
                $item = DB::table('items')->find($row->item_id);
                if ($item->is_stock_item && bccomp((string) $row->stock_qty, '0', 6) > 0) {
                    $moves[$r] = ['item_id' => (int) $item->id, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => (string) $row->stock_qty, 'batch_id' => $row->batch_id,
                        'incoming_rate' => bcdiv($this->base((string) $row->net_amount, $invoice), (string) $row->stock_qty, 9),
                        'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) $company->stock_adjustment_account_id, 'cost_center_id' => $row->cost_center_id];
                }
            }
            if ($moves) {
                $posted = $this->stock->post($invoice, $company->id, $date, array_values($moves));
                $values = array_combine(array_keys($moves), $posted);
                $this->recordBatchesAndSerials($invoice);
            }
        }

        foreach ($rows as $r => $row) {
            $amount = $this->base((string) $row->net_amount, $invoice);
            $total = bcadd($total, $amount, 3);
            if ($this->viaReceipt($row, $invoice, $company)) {
                // Clears what the receipt booked for this quantity; a different invoice price goes to stock adjustment.
                $receipt = $row->pr_detail_id ? DB::table('purchase_receipt_items')->find($row->pr_detail_id) : null;
                $booked = $receipt && bccomp((string) $receipt->stock_qty, '0', 6) > 0
                    ? TaxCalculator::round(bcdiv(bcmul((string) $receipt->base_net_amount, (string) $row->stock_qty, 9), (string) $receipt->stock_qty, 9))
                    : $amount;
                $lines[] = ['account_id' => (int) $company->stock_received_not_billed_account_id, 'debit' => $booked, 'credit' => '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
                if (bccomp($rest = bcsub($amount, $booked, 3), '0', 3) !== 0) {
                    $lines[] = ['account_id' => (int) $company->stock_adjustment_account_id, 'debit' => bccomp($rest, '0', 3) > 0 ? $rest : '0', 'credit' => bccomp($rest, '0', 3) < 0 ? ltrim($rest, '-') : '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => __('Price differs from the receipt')];
                }
            } elseif (isset($values[$r])) {
                // The stock account takes exactly what the stock is worth; a rounding remainder goes to stock adjustment.
                $lines[] = ['account_id' => (int) $company->default_inventory_account_id, 'debit' => $values[$r], 'credit' => '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
                if (bccomp($rest = bcsub($amount, $values[$r], 3), '0', 3) !== 0) {
                    $lines[] = ['account_id' => (int) $company->stock_adjustment_account_id, 'debit' => bccomp($rest, '0', 3) > 0 ? $rest : '0', 'credit' => bccomp($rest, '0', 3) < 0 ? ltrim($rest, '-') : '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey()];
                }
            } else {
                $lines[] = ['account_id' => (int) $row->expense_account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
            }
        }
        foreach ($this->documents->rows($invoice, 'taxes') as $tax) {
            $amount = $this->base((string) $tax->tax_amount, $invoice);
            $total = bcadd($total, $amount, 3);
            $lines[] = ['account_id' => (int) $tax->account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $invoice->cost_center_id, 'remarks' => $tax->description];
        }

        $withheld = $this->base((string) $invoice->withholding_amount, $invoice);
        if (bccomp($withheld, '0', 3) > 0) {
            $account = DB::table('suppliers')->join('tax_withholding_categories', 'tax_withholding_categories.id', '=', 'suppliers.tax_withholding_category_id')
                ->where('suppliers.id', $invoice->supplier_id)->value('tax_withholding_categories.account_id');
            $lines[] = ['account_id' => (int) $account, 'debit' => '0', 'credit' => $withheld, 'cost_center_id' => $invoice->cost_center_id, 'remarks' => __('Tax withheld')];
        }
        // What is owed goes to the account kept on the invoice: its territory's payable account, or the company's.
        $lines[] = ['account_id' => (int) ($invoice->payable_account_id ?: $company->default_payable_account_id), 'debit' => '0', 'credit' => bcsub($total, $withheld, 3),
            'party_type' => 'supplier', 'party_id' => (int) $invoice->supplier_id, 'cost_center_id' => $invoice->cost_center_id];

        $this->ledger->post($invoice, $company->id, $date, array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
        DB::table('purchase_invoices')->where('id', $invoice->getKey())->update(['base_grand_total' => $total]);
    }
}
