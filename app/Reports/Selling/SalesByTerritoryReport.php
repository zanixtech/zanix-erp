<?php

namespace App\Reports\Selling;

use App\Metadata\LinkOptions;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use App\Selling\Territories;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;

/**
 * Sales per territory (spec §6.3, like ERPNext's Territory-wise Sales): what
 * was quoted, ordered, invoiced and returned in each territory, before taxes
 * and in the company's currency. Each document counts in the territory it was
 * made for.
 */
class SalesByTerritoryReport extends AccountingReport
{
    public static function key(): string
    {
        return 'sales-by-territory';
    }

    public function label(): string
    {
        return __('Sales by Territory');
    }

    public function description(): string
    {
        return __('Quoted, ordered, invoiced and returned in each territory.');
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
            Select::make('territory_id')->label(__('Territory'))->searchable()->live()
                ->helperText(__('Includes the zones inside it.'))
                ->getSearchResultsUsing(fn (?string $search) => app(LinkOptions::class)->search('territory', $search))
                ->getOptionLabelUsing(fn ($value) => app(LinkOptions::class)->label('territory', $value)),
        ];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['territory_id' => null];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $only = filled($filters['territory_id'] ?? null) ? Territories::withZones((int) $filters['territory_id']) : null;

        // Net total in the company's currency, per territory (null: none), for one kind of document.
        $sum = fn (string $table) => DB::table($table)
            ->where(['company_id' => $company->id, 'docstatus' => 1])->whereBetween('posting_date', [$from, $to])
            ->when($only !== null, fn ($q) => $q->whereIn('territory_id', $only))
            ->groupBy('territory_id')
            ->get(['territory_id', DB::raw('count(*) as documents'), DB::raw('coalesce(sum(round(net_total * coalesce(nullif(conversion_rate, 0), 1), 3)), 0) as amount')])
            ->keyBy(fn ($r) => (string) $r->territory_id);

        $figures = ['quotations' => $sum('quotations'), 'orders' => $sum('sales_orders'), 'invoiced' => $sum('sales_invoices'), 'returned' => $sum('sales_returns')];
        $ids = collect($figures)->flatMap(fn ($rows) => $rows->keys())->unique();
        $names = DB::table('territories')->whereIn('id', $ids->filter()->all())->pluck('territory_name', 'id');

        $rows = $ids->map(function (string $id) use ($figures, $names) {
            $amount = fn (string $kind) => (string) ($figures[$kind]->get($id)?->amount ?? '0');

            return [
                'territory' => $id === '' ? __('No territory') : (string) $names->get((int) $id),
                'quotations' => bcadd($amount('quotations'), '0', 3),
                'orders' => bcadd($amount('orders'), '0', 3),
                'invoices' => (string) ($figures['invoiced']->get($id)?->documents ?? 0),
                'invoiced' => bcadd($amount('invoiced'), '0', 3),
                'returned' => bcadd($amount('returned'), '0', 3),
                'net' => bcsub($amount('invoiced'), $amount('returned'), 3),
            ];
        })->sortBy(fn ($r) => [$r['territory'] === __('No territory') ? 1 : 0, $r['territory']])->values()->all();
        $total = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$key], 3), '0');

        return new ReportResult(
            columns: [
                ['key' => 'territory', 'label' => __('Territory')],
                ['key' => 'quotations', 'label' => __('Quoted'), 'type' => 'currency'],
                ['key' => 'orders', 'label' => __('Ordered'), 'type' => 'currency'],
                ['key' => 'invoices', 'label' => __('Invoices')],
                ['key' => 'invoiced', 'label' => __('Invoiced'), 'type' => 'currency'],
                ['key' => 'returned', 'label' => __('Returned'), 'type' => 'currency'],
                ['key' => 'net', 'label' => __('Net Sales'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['territory' => __('Total'), 'quotations' => $total('quotations'), 'orders' => $total('orders'), 'invoices' => (string) collect($rows)->sum('invoices'),
                'invoiced' => $total('invoiced'), 'returned' => $total('returned'), 'net' => $total('net')],
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            notes: [__('Submitted documents, before taxes, in the company\'s currency. Each document counts in the territory it was made for.')],
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }
}
