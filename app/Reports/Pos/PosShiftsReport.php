<?php

namespace App\Reports\Pos;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/** Cashier shifts (spec §6.4): sales, and expected against counted money per payment method, with the differences. */
class PosShiftsReport extends AccountingReport
{
    public static function key(): string
    {
        return 'pos-shifts';
    }

    public function label(): string
    {
        return __('Cashier Shifts');
    }

    public function description(): string
    {
        return __('Each shift\'s sales and, per payment method, the money expected against the money counted.');
    }

    public function docType(): string
    {
        return 'pos_shift';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), ...$this->dateFields()];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user);
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $shifts = DB::table('pos_shifts as s')->join('pos_profiles as p', 'p.id', '=', 's.pos_profile_id')
            ->where('s.company_id', $company->id)->where('s.docstatus', '!=', 2)->whereBetween('s.posting_date', [$from, $to])
            ->orderBy('s.posting_date')->orderBy('s.id')->get(['s.*', 'p.profile_name']);
        $counts = DB::table('pos_shift_counts as c')->join('payment_methods as m', 'm.id', '=', 'c.payment_method_id')
            ->where('c.parent_type', 'pos_shift')->whereIn('c.parent_id', $shifts->pluck('id'))->orderBy('c.idx')
            ->get(['c.*', 'm.method_name'])->groupBy('parent_id');

        $rows = [];
        foreach ($shifts as $shift) {
            $rows[] = ['shift' => $shift->name.' · '.$shift->profile_name, '_url' => EditDocument::getUrl(['doctype' => 'pos_shift', 'id' => $shift->id]), '_bold' => true,
                'cashier' => $shift->cashier, 'status' => __($shift->status), 'sales' => (string) $shift->total_sales, 'difference' => (string) $shift->total_difference];
            foreach ($counts->get($shift->id, collect()) as $count) {
                $rows[] = ['shift' => $count->method_name, '_indent' => 1, 'opening' => $count->opening_amount, 'expected' => $count->expected_amount,
                    'counted' => $count->counted_amount, 'difference' => $count->difference];
            }
        }

        return new ReportResult(
            columns: [
                ['key' => 'shift', 'label' => __('Shift')],
                ['key' => 'cashier', 'label' => __('Cashier')],
                ['key' => 'status', 'label' => __('Status')],
                ['key' => 'sales', 'label' => __('Sales'), 'type' => 'currency'],
                ['key' => 'opening', 'label' => __('Opening'), 'type' => 'currency'],
                ['key' => 'expected', 'label' => __('Expected'), 'type' => 'currency'],
                ['key' => 'counted', 'label' => __('Counted'), 'type' => 'currency'],
                ['key' => 'difference', 'label' => __('Difference'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['shift' => __('Total'), 'sales' => $shifts->reduce(fn (string $s, $r) => bcadd($s, (string) $r->total_sales, 3), '0'),
                'difference' => $shifts->reduce(fn (string $s, $r) => bcadd($s, (string) $r->total_difference, 3), '0')],
            decimals: self::decimals($company),
            notes: [__('Expected = opening + money taken − money paid back during the shift. A negative difference is money missing.')],
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }
}
