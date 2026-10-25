<?php

namespace App\Reports\Selling;

use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/** Loyalty points per customer (spec §6.3): earned, spent, taken back by returns, expired and left. */
class LoyaltyReport extends AccountingReport
{
    public static function key(): string
    {
        return 'loyalty-points';
    }

    public function label(): string
    {
        return __('Loyalty Points');
    }

    public function description(): string
    {
        return __('Each customer\'s points: earned, spent, taken back by returns, expired and left to spend.');
    }

    public function docType(): string
    {
        return 'customer';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user)];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id']];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $today = now()->toDateString();
        $entries = DB::table('loyalty_point_entries as e')->join('customers as c', 'c.id', '=', 'e.customer_id')->join('loyalty_programs as p', 'p.id', '=', 'e.loyalty_program_id')
            ->where(['e.company_id' => $company->id, 'e.is_cancelled' => false])
            ->get(['e.*', 'c.customer_name', 'c.phone', 'p.program_name', 'p.point_value']);

        $rows = $entries->groupBy('customer_id')->map(function ($mine) use ($today) {
            $earned = $mine->where('points', '>', 0);
            $live = $earned->filter(fn ($e) => $e->expiry_date === null || $e->expiry_date >= $today);
            $balance = $live->sum(fn ($e) => $e->points - $e->used);

            return ['customer' => $mine->first()->customer_name, 'phone' => $mine->first()->phone, 'program' => $mine->first()->program_name,
                'earned' => (string) $earned->sum('points'),
                'spent' => (string) -$mine->where('points', '<', 0)->where('voucher_type', 'sales_invoice')->sum('points'),
                'returned' => (string) -$mine->where('points', '<', 0)->where('voucher_type', 'sales_return')->sum('points'),
                'expired' => (string) $earned->reject(fn ($e) => $e->expiry_date === null || $e->expiry_date >= $today)->sum(fn ($e) => $e->points - $e->used),
                'balance' => (string) $balance, 'value' => bcmul((string) $balance, (string) $mine->first()->point_value, 3)];
        })->sortBy('customer')->values()->all();

        return new ReportResult(
            columns: [
                ['key' => 'customer', 'label' => __('Customer')],
                ['key' => 'phone', 'label' => __('Phone')],
                ['key' => 'program', 'label' => __('Program')],
                ['key' => 'earned', 'label' => __('Earned')],
                ['key' => 'spent', 'label' => __('Spent')],
                ['key' => 'returned', 'label' => __('Taken Back by Returns')],
                ['key' => 'expired', 'label' => __('Expired')],
                ['key' => 'balance', 'label' => __('Left')],
                ['key' => 'value', 'label' => __('Worth'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['customer' => __('Total'), 'value' => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, $r['value'], 3), '0')],
            decimals: self::decimals($company),
            subtitle: $company->name.' · '.__('As of :date', ['date' => $today]),
        );
    }
}
