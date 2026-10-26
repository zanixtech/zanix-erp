<?php

namespace App\Reports\Selling;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Late payers (spec §6.3): customers with instalments (or payments) past their due date. */
class LatePayersReport extends AccountingReport
{
    public static function key(): string
    {
        return 'late-payers';
    }

    public function label(): string
    {
        return __('Late Payers');
    }

    public function description(): string
    {
        return __('Customers with instalments past their due date: how many, how much and how late.');
    }

    public function docType(): string
    {
        return 'sales_invoice';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), Toggle::make('instalments_only')->label(__('Instalment sales only'))->live()];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id'], 'instalments_only' => true];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $today = now()->toDateString();

        $late = DB::table('payment_schedules as s')->join('sales_invoices as i', fn ($j) => $j->on('i.id', '=', 's.parent_id')->where('s.parent_type', 'sales_invoice'))
            ->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->where(['i.company_id' => $company->id, 'i.docstatus' => 1])->where('s.outstanding', '>', 0)->where('s.due_date', '<', $today)
            ->when(! empty($filters['instalments_only']), fn ($q) => $q->where('i.instalment_count', '>', 0))
            ->get(['i.id', 'i.name', 'i.conversion_rate', 'i.outstanding_amount', 's.due_date', 's.outstanding', 'c.customer_name', 'c.phone']);

        $rows = $late->groupBy('id')->map(function ($group) use ($today) {
            $first = $group->first();
            $oldest = $group->min('due_date');
            $base = fn (string $amount) => bcadd(bcmul($amount, (string) ($first->conversion_rate ?: '1'), 9), '0.0005', 3);

            return ['customer' => $first->customer_name, 'phone' => $first->phone, 'invoice' => $first->name, '_url' => EditDocument::getUrl(['doctype' => 'sales_invoice', 'id' => $first->id]),
                'count' => (string) $group->count(), 'late' => $base($group->reduce(fn (string $s, $r) => bcadd($s, (string) $r->outstanding, 3), '0')),
                'still_owed' => $base((string) $first->outstanding_amount), 'oldest' => (string) $oldest,
                'days' => (string) Carbon::parse($oldest)->diffInDays(Carbon::parse($today))];
        })->sortByDesc(fn ($r) => (int) $r['days'])->values()->all();
        $sum = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$key], 3), '0');

        return new ReportResult(
            columns: [
                ['key' => 'customer', 'label' => __('Customer')],
                ['key' => 'phone', 'label' => __('Phone')],
                ['key' => 'invoice', 'label' => __('Invoice')],
                ['key' => 'count', 'label' => __('Instalments Late')],
                ['key' => 'late', 'label' => __('Amount Late'), 'type' => 'currency'],
                ['key' => 'still_owed', 'label' => __('Still Owed in All'), 'type' => 'currency'],
                ['key' => 'oldest', 'label' => __('Oldest Due'), 'type' => 'date'],
                ['key' => 'days', 'label' => __('Days Late')],
            ],
            rows: $rows,
            totals: ['customer' => __('Total'), 'late' => $sum('late'), 'still_owed' => $sum('still_owed')],
            decimals: self::decimals($company),
            subtitle: $company->name.' · '.__('As of :date', ['date' => $today]),
        );
    }
}
