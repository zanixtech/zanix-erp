<?php

namespace App\Reports\Selling;

use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Facades\DB;

/** Referral codes (spec §6.3): sales, discount given and rewards owed or paid, per code or per source. */
class ReferralReport extends AccountingReport
{
    public static function key(): string
    {
        return 'referrals';
    }

    public function label(): string
    {
        return __('Referral Codes');
    }

    public function description(): string
    {
        return __('Sales, discount given and rewards owed or paid, per referral code or per source.');
    }

    public function docType(): string
    {
        return 'referral_code';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), ...$this->dateFields(), Toggle::make('by_source')->label(__('One line per source'))->live()];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['by_source' => false];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);

        $sales = DB::table('sales_invoices as i')->join('referral_codes as c', 'c.id', '=', 'i.referral_code_id')
            ->leftJoin('customers as owner', 'owner.id', '=', 'c.customer_id')
            ->where(['i.company_id' => $company->id, 'i.docstatus' => 1])->whereBetween('i.posting_date', [$from, $to])
            ->get(['i.id', 'i.net_total', 'i.referral_discount', 'i.conversion_rate', 'c.id as code_id', 'c.code', 'c.source_type',
                DB::raw('coalesce(owner.customer_name, c.source_name) as source')]);
        $rewards = DB::table('referral_rewards')->whereIn('sales_invoice_id', $sales->pluck('id'))->where('status', '!=', 'Cancelled')->get()->groupBy('sales_invoice_id');

        $groups = $sales->groupBy(fn ($s) => ! empty($filters['by_source']) ? $s->source_type.' · '.$s->source : $s->code);
        $rows = $groups->map(function ($invoices, $key) use ($rewards, $filters) {
            $sum = fn (callable $value) => $invoices->reduce(fn (string $s, $i) => bcadd($s, (string) $value($i), 3), '0');
            $own = $invoices->flatMap(fn ($i) => $rewards->get($i->id, collect()));
            $money = fn (array $statuses) => $own->whereIn('status', $statuses)->reduce(fn (string $s, $r) => bcadd($s, (string) ($r->amount ?? '0'), 3), '0');

            return [
                'key' => $key, 'source' => ! empty($filters['by_source']) ? null : $invoices->first()->source_type.' · '.$invoices->first()->source,
                'invoices' => (string) $invoices->count(),
                'sales' => $sum(fn ($i) => bcmul((string) $i->net_total, (string) ($i->conversion_rate ?: '1'), 3)),
                'discount' => $sum(fn ($i) => bcmul((string) $i->referral_discount, (string) ($i->conversion_rate ?: '1'), 3)),
                'owed' => $money(['Owed']), 'paid' => $money(['Paid']),
                'other' => (string) $own->whereIn('status', ['Pending', 'To Give'])->count(),
            ];
        })->sortBy('key')->values()->all();
        $total = fn (string $k) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$k], 3), '0');

        return new ReportResult(
            columns: array_values(array_filter([
                ['key' => 'key', 'label' => ! empty($filters['by_source']) ? __('Source') : __('Code')],
                empty($filters['by_source']) ? ['key' => 'source', 'label' => __('Source')] : null,
                ['key' => 'invoices', 'label' => __('Invoices')],
                ['key' => 'sales', 'label' => __('Sales (Net)'), 'type' => 'currency'],
                ['key' => 'discount', 'label' => __('Discount Given'), 'type' => 'currency'],
                ['key' => 'owed', 'label' => __('Rewards Owed'), 'type' => 'currency'],
                ['key' => 'paid', 'label' => __('Rewards Paid'), 'type' => 'currency'],
                ['key' => 'other', 'label' => __('To Decide or Give')],
            ])),
            rows: $rows,
            totals: ['key' => __('Total'), 'sales' => $total('sales'), 'discount' => $total('discount'), 'owed' => $total('owed'), 'paid' => $total('paid')],
            decimals: self::decimals($company),
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }
}
