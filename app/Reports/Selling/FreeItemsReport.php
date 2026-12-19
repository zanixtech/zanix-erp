<?php

namespace App\Reports\Selling;

use App\Forms\Input;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/**
 * As NLD had it: the free items given on sales invoices, less those that
 * came back on returns, per customer (or per item): how many, what they
 * would have sold for at the price list, and what they cost from stock.
 */
class FreeItemsReport extends AccountingReport
{
    public static function key(): string
    {
        return 'free-items';
    }

    public function label(): string
    {
        return __('Free Items Given');
    }

    public function description(): string
    {
        return __('Free items on sales invoices, per customer or per item: quantity, value at the price list and stock cost.');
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
            Input::link('item_id', __('Item'), 'item'),
            Input::toggle('by_item', __('One line per item')),
        ];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['from_date' => now()->startOfMonth()->toDateString(), 'to_date' => now()->toDateString(),
            'customer_id' => null, 'item_id' => null, 'by_item' => false];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $byItem = ! empty($filters['by_item']);

        // Given on invoices (+) and brought back on returns (−), each with its stock cost.
        $lines = collect(['sales_invoice' => ['sales_invoices', 'sales_invoice_items', 1], 'sales_return' => ['sales_returns', 'sales_return_items', -1]])
            ->flatMap(fn ($spec, $type) => DB::table("{$spec[1]} as r")->join("{$spec[0]} as d", 'd.id', '=', 'r.parent_id')
                ->leftJoin('stock_ledger_entries as s', fn ($j) => $j->on('s.voucher_detail_id', '=', 'r.id')->where(['s.voucher_type' => $type, 's.is_cancelled' => false]))
                ->where(['r.parent_type' => $type, 'r.is_free_item' => true, 'd.company_id' => $company->id, 'd.docstatus' => 1])->whereBetween('d.posting_date', [$from, $to])
                ->when(filled($filters['customer_id'] ?? null), fn ($q) => $q->where('d.customer_id', (int) $filters['customer_id']))
                ->when(filled($filters['item_id'] ?? null), fn ($q) => $q->where('r.item_id', (int) $filters['item_id']))
                ->groupBy('r.id', 'd.customer_id', 'r.item_id', 'r.stock_qty', 'r.qty', 'r.price_list_rate', 'r.amount', 'd.conversion_rate')
                ->get(['d.customer_id', 'r.item_id', 'r.stock_qty', 'r.qty', 'r.price_list_rate', 'r.amount', 'd.conversion_rate', DB::raw('coalesce(sum(s.stock_value_difference), 0) as value')])
                ->map(fn ($r) => (object) [
                    'customer_id' => (int) $r->customer_id, 'item_id' => (int) $r->item_id,
                    'qty' => bcmul((string) $r->stock_qty, (string) $spec[2], 6),
                    'list' => bcmul(bcmul(bcmul((string) ($r->price_list_rate ?? '0'), (string) $r->qty, 9), (string) $r->conversion_rate, 9), (string) $spec[2], 3),
                    'charged' => bcmul(bcmul((string) $r->amount, (string) $r->conversion_rate, 9), (string) $spec[2], 3),
                    'cost' => bcmul((string) $r->value, '-1', 3), // out of stock is negative in the ledger, back in is positive
                ]));

        $customers = DB::table('customers')->whereIn('id', $lines->pluck('customer_id')->unique())->pluck('customer_name', 'id');
        $items = DB::table('items')->leftJoin('uoms', 'uoms.id', '=', 'items.stock_uom_id')->whereIn('items.id', $lines->pluck('item_id')->unique())
            ->get(['items.id', 'items.name', 'items.item_name', 'uoms.uom_name'])->keyBy('id');
        $add = fn ($group) => [
            'qty' => $group->reduce(fn ($s, $l) => bcadd($s, $l->qty, 6), '0'),
            'list' => $group->reduce(fn ($s, $l) => bcadd($s, $l->list, 3), '0'),
            'charged' => $group->reduce(fn ($s, $l) => bcadd($s, $l->charged, 3), '0'),
            'cost' => $group->reduce(fn ($s, $l) => bcadd($s, $l->cost, 3), '0'),
        ];
        $item = fn (int $id) => ($i = $items[$id] ?? null) ? $i->name.' · '.$i->item_name : '#'.$id;
        $qty = fn (string $q) => rtrim(rtrim($q, '0'), '.') ?: '0';

        $rows = $lines->groupBy(fn ($l) => $byItem ? $l->item_id : $l->customer_id.'-'.$l->item_id)->map(function ($group) use ($byItem, $add, $item, $customers, $items, $qty) {
            $first = $group->first();
            $sum = $add($group);

            return ($byItem ? ['item' => $item($first->item_id), 'customers' => (string) $group->pluck('customer_id')->unique()->count()]
                : ['customer' => $customers[$first->customer_id] ?? '#'.$first->customer_id, 'item' => $item($first->item_id)])
                + ['qty' => $qty($sum['qty']), 'uom' => $items[$first->item_id]->uom_name ?? '', 'list' => $sum['list'], 'charged' => $sum['charged'], 'cost' => $sum['cost']];
        })->sortBy(fn ($r) => ($r['customer'] ?? '').'|'.$r['item'], SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        $total = $add($lines);

        return new ReportResult(
            columns: array_values(array_filter([
                $byItem ? null : ['key' => 'customer', 'label' => __('Customer')],
                ['key' => 'item', 'label' => __('Item')],
                $byItem ? ['key' => 'customers', 'label' => __('Customers')] : null,
                ['key' => 'qty', 'label' => __('Quantity')],
                ['key' => 'uom', 'label' => __('Unit')],
                ['key' => 'list', 'label' => __('Value at Price List'), 'type' => 'currency'],
                ['key' => 'charged', 'label' => __('Charged'), 'type' => 'currency'],
                ['key' => 'cost', 'label' => __('Stock Cost'), 'type' => 'currency'],
            ])),
            rows: $rows,
            totals: [$byItem ? 'item' : 'customer' => __('Total'), 'list' => $total['list'], 'charged' => $total['charged'], 'cost' => $total['cost']],
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            notes: [__('Rows marked free on submitted sales invoices dated in the period, less free rows on returns. Quantity is in the item\'s stock unit. Value at Price List is what they would have sold for; Charged is normally 0; Stock Cost is what they cost from stock (only when the invoice moved stock). In the company\'s currency.')],
            subtitle: $company->name.' · '.__(':from to :to', ['from' => $from, 'to' => $to]),
        );
    }
}
