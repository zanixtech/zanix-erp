<?php

namespace App\Reports\Selling;

use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use App\Selling\Territories;
use Illuminate\Support\Facades\DB;

/**
 * As NLD had it: each sales invoice with the discounts on it, what was
 * returned and discounted after the sale, the net sale, what was collected
 * and what is still owed, in the company's currency.
 */
class SalesAndDiscountsReport extends AccountingReport
{
    public static function key(): string
    {
        return 'sales-and-discounts';
    }

    public function label(): string
    {
        return __('Sales and Discounts');
    }

    public function description(): string
    {
        return __('Each sales invoice: discounts on it, returns, discounts given after the sale, the net sale, what was collected and what is still owed.');
    }

    public function docType(): string
    {
        return 'sales_invoice';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            ...$this->dateFields(),
            Input::link('customer_id', __('Customer'), 'customer'),
            Input::link('territory_id', __('Territory'), 'territory')->help(__('Includes the zones inside it.')),
            Input::link('sales_person_id', __('Sales Person'), 'sales_person'),
        ];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['from_date' => now()->startOfMonth()->toDateString(), 'to_date' => now()->toDateString(),
            'customer_id' => null, 'territory_id' => null, 'sales_person_id' => null];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $territories = filled($filters['territory_id'] ?? null) ? Territories::withZones((int) $filters['territory_id']) : null;

        $invoices = DB::table('sales_invoices as i')->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->where(['i.company_id' => $company->id, 'i.docstatus' => 1])->whereBetween('i.posting_date', [$from, $to])
            ->when(filled($filters['customer_id'] ?? null), fn ($q) => $q->where('i.customer_id', (int) $filters['customer_id']))
            ->when($territories !== null, fn ($q) => $q->whereIn('i.territory_id', $territories))
            ->when(filled($filters['sales_person_id'] ?? null), fn ($q) => $q->where('i.sales_person_id', (int) $filters['sales_person_id']))
            ->orderBy('i.posting_date')->orderBy('i.id')
            ->get(['i.id', 'i.name', 'i.posting_date', 'i.status', 'i.conversion_rate', 'i.grand_total', 'i.base_grand_total', 'i.withholding_amount', 'i.outstanding_amount',
                'i.discount_amount', 'c.customer_name']);
        $ids = $invoices->pluck('id')->all();

        $lineDiscounts = DB::table('sales_invoice_items')->where('parent_type', 'sales_invoice')->whereIn('parent_id', $ids)->where('is_free_item', false)
            ->groupBy('parent_id')->selectRaw('parent_id, sum(coalesce(discount_amount, greatest(coalesce(price_list_rate, 0) - rate, 0) * qty)) as amount')->pluck('amount', 'parent_id');
        $returns = DB::table('sales_returns')->where('docstatus', 1)->whereIn('return_against_id', $ids)->groupBy('return_against_id')
            ->selectRaw('return_against_id, sum(base_grand_total) as base, sum(applied_to_invoice) as applied')->get()->keyBy('return_against_id');
        $discounts = DB::table('invoice_discounts')->where('docstatus', 1)->whereIn('sales_invoice_id', $ids)->groupBy('sales_invoice_id')
            ->selectRaw('sales_invoice_id, sum(amount) as amount, sum(base_amount) as base')->get()->keyBy('sales_invoice_id');

        $rows = [];
        $base = fn ($amount, $rate) => bcmul((string) ($amount ?? '0'), (string) $rate, 3);
        foreach ($invoices as $i) {
            $return = $returns[$i->id] ?? null;
            $discount = $discounts[$i->id] ?? null;
            $returned = bcadd((string) ($return->base ?? '0'), '0', 3);
            $after = bcadd((string) ($discount->base ?? '0'), '0', 3);
            // Paid: what the invoice came to, less what was withheld, taken off by returns or discounts, and still owed (payments, credit used, paid at the sale).
            $collected = bcsub(bcsub(bcsub(bcsub((string) $i->grand_total, (string) $i->withholding_amount, 3), (string) ($return->applied ?? '0'), 3), (string) ($discount->amount ?? '0'), 3), (string) $i->outstanding_amount, 3);
            $grand = bcadd((string) ($i->base_grand_total ?? $base($i->grand_total, $i->conversion_rate)), '0', 3);
            $rows[] = [
                'date' => (string) $i->posting_date, 'invoice' => $i->name, '_url' => DocumentUrls::edit('sales_invoice', (int) $i->id), 'customer' => $i->customer_name, 'status' => __($i->status),
                'line_discounts' => $base($lineDiscounts[$i->id] ?? '0', $i->conversion_rate), 'invoice_discount' => $base($i->discount_amount, $i->conversion_rate),
                'grand_total' => $grand, 'returned' => $returned, 'discount_after' => $after, 'net' => bcsub(bcsub($grand, $returned, 3), $after, 3),
                'withheld' => $base($i->withholding_amount, $i->conversion_rate), 'collected' => $base($collected, $i->conversion_rate), 'outstanding' => $base($i->outstanding_amount, $i->conversion_rate),
            ];
        }
        $money = ['line_discounts', 'invoice_discount', 'grand_total', 'returned', 'discount_after', 'net', 'withheld', 'collected', 'outstanding'];
        $sum = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, $r[$key], 3), '0');
        $totals = ['invoice' => __('Total')] + collect($money)->mapWithKeys(fn ($k) => [$k => $sum($k)])->all();
        $withheld = bccomp($totals['withheld'], '0', 3) !== 0;

        return new ReportResult(
            columns: array_values(array_filter([
                ['key' => 'date', 'label' => __('Date'), 'type' => 'date'],
                ['key' => 'invoice', 'label' => __('Invoice')],
                ['key' => 'customer', 'label' => __('Customer')],
                ['key' => 'status', 'label' => __('Status')],
                ['key' => 'line_discounts', 'label' => __('Line Discounts'), 'type' => 'currency'],
                ['key' => 'invoice_discount', 'label' => __('Invoice Discount'), 'type' => 'currency'],
                ['key' => 'grand_total', 'label' => __('Grand Total'), 'type' => 'currency'],
                ['key' => 'returned', 'label' => __('Returned'), 'type' => 'currency'],
                ['key' => 'discount_after', 'label' => __('Discount After Sale'), 'type' => 'currency'],
                ['key' => 'net', 'label' => __('Net Sales'), 'type' => 'currency'],
                $withheld ? ['key' => 'withheld', 'label' => __('Tax Withheld'), 'type' => 'currency'] : null,
                ['key' => 'collected', 'label' => __('Collected'), 'type' => 'currency'],
                ['key' => 'outstanding', 'label' => __('Outstanding'), 'type' => 'currency'],
            ])),
            rows: $rows,
            totals: $totals,
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            notes: [__('Submitted invoices dated in the period, in the company\'s currency. Line discounts are below the price list; the invoice discount is the one on its total; both are already in the grand total. Net Sales = Grand Total − Returned − Discount After Sale. Collected is what was paid on the invoice, including credit used and what was paid at the sale. A return not taken off the invoice was refunded or kept as the customer\'s credit.')],
            subtitle: $company->name.' · '.__(':from to :to', ['from' => $from, 'to' => $to]),
        );
    }
}
