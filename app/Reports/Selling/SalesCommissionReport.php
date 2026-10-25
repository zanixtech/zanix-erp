<?php

namespace App\Reports\Selling;

use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Facades\DB;

/** Sales commission per salesperson (spec §6.3): their invoices' net sales, returns taken off, and the commission. */
class SalesCommissionReport extends AccountingReport
{
    public static function key(): string
    {
        return 'sales-commission';
    }

    public function label(): string
    {
        return __('Sales Commission');
    }

    public function description(): string
    {
        return __('Net sales and commission per salesperson, with returns taken off.');
    }

    public function docType(): string
    {
        return 'sales_invoice';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), ...$this->dateFields(), Toggle::make('paid_only')->label(__('Only invoices fully paid'))->live()];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['paid_only' => false];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);

        $invoices = DB::table('sales_invoices as i')->join('sales_persons as p', 'p.id', '=', 'i.sales_person_id')
            ->where(['i.company_id' => $company->id, 'i.docstatus' => 1])->whereBetween('i.posting_date', [$from, $to])
            ->when(! empty($filters['paid_only']), fn ($q) => $q->where('i.outstanding_amount', '<=', 0))
            ->get(['i.id', 'i.net_total', 'i.conversion_rate', 'i.commission_rate', 'i.total_commission', 'p.id as person_id', 'p.person_name']);
        // Returns against these invoices take their share of the sale and the commission back.
        $returns = DB::table('sales_returns')->whereIn('return_against_id', $invoices->pluck('id'))->where('docstatus', 1)
            ->get(['return_against_id', 'net_total', 'conversion_rate'])->groupBy('return_against_id');

        $rows = $invoices->groupBy('person_id')->map(function ($mine) use ($returns) {
            $sales = $returned = $commission = '0';
            foreach ($mine as $i) {
                $sales = bcadd($sales, bcmul((string) $i->net_total, (string) ($i->conversion_rate ?: '1'), 3), 3);
                $back = $returns->get($i->id, collect())->reduce(fn (string $s, $r) => bcadd($s, bcmul((string) $r->net_total, (string) ($r->conversion_rate ?: '1'), 3), 3), '0');
                $returned = bcadd($returned, $back, 3);
                $commission = bcadd($commission, bcsub((string) $i->total_commission, bcdiv(bcmul($back, (string) ($i->commission_rate ?? '0'), 9), '100', 3), 3), 3);
            }

            return ['person' => $mine->first()->person_name, 'invoices' => (string) $mine->count(), 'sales' => $sales, 'returns' => $returned,
                'net' => bcsub($sales, $returned, 3), 'commission' => $commission];
        })->sortBy('person')->values()->all();
        $sum = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$key], 3), '0');

        return new ReportResult(
            columns: [
                ['key' => 'person', 'label' => __('Sales Person')],
                ['key' => 'invoices', 'label' => __('Invoices')],
                ['key' => 'sales', 'label' => __('Net Sales'), 'type' => 'currency'],
                ['key' => 'returns', 'label' => __('Returns'), 'type' => 'currency'],
                ['key' => 'net', 'label' => __('After Returns'), 'type' => 'currency'],
                ['key' => 'commission', 'label' => __('Commission'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['person' => __('Total'), 'sales' => $sum('sales'), 'returns' => $sum('returns'), 'net' => $sum('net'), 'commission' => $sum('commission')],
            decimals: self::decimals($company),
            notes: [__('Net sales are before taxes, in the company\'s currency. Pay commission through payroll or a journal entry.')],
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }
}
