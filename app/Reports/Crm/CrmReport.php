<?php

namespace App\Reports\Crm;

use App\Crm\CrmDocTypes;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;

/** The CRM at a glance (spec §6.7): leads of a period per stage, source or owner, how many were won, and why others were lost. */
class CrmReport extends AccountingReport
{
    public static function key(): string
    {
        return 'crm-leads';
    }

    public function label(): string
    {
        return __('Leads');
    }

    public function description(): string
    {
        return __('Leads of a period by stage, source or owner: how many, their value, how many were won, and why others were lost.');
    }

    public function docType(): string
    {
        return 'lead';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), ...$this->dateFields(),
            Select::make('by')->label(__('Group by'))->live()->selectablePlaceholder(false)
                ->options(['stage' => __('Stage'), 'source' => __('Source'), 'owner' => __('Owner'), 'lost_reason' => __('Lost because')])];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['by' => 'source'];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $by = in_array($filters['by'] ?? '', ['stage', 'source', 'owner', 'lost_reason'], true) ? $filters['by'] : 'source';
        $leads = DB::table('leads')->where('company_id', $company->id)->whereBetween(DB::raw('created_at::date'), [$from, $to])
            ->when($by === 'lost_reason', fn ($q) => $q->where('stage', 'Lost'))->get();

        $rows = $leads->groupBy(fn ($l) => $l->{$by} ?: '—')->map(function ($group, $key) use ($by) {
            $won = $group->where('stage', 'Won')->count();
            $closed = $won + $group->where('stage', 'Lost')->count();

            return ['group' => $by === 'stage' || $by === 'source' ? __($key) : $key, 'leads' => (string) $group->count(),
                'open' => (string) $group->whereIn('stage', CrmDocTypes::OPEN)->count(), 'won' => (string) $won, 'lost' => (string) $group->where('stage', 'Lost')->count(),
                'rate' => $closed ? round(100 * $won / $closed).'%' : '', 'value' => (string) $group->whereIn('stage', [...CrmDocTypes::OPEN, 'Won'])->sum(fn ($l) => (float) $l->expected_value)];
        })->sortByDesc(fn ($r) => (int) $r['leads'])->values()->all();

        return new ReportResult(
            columns: [
                ['key' => 'group', 'label' => ['stage' => __('Stage'), 'source' => __('Source'), 'owner' => __('Owner'), 'lost_reason' => __('Lost because')][$by]],
                ['key' => 'leads', 'label' => __('Leads')],
                ['key' => 'open', 'label' => __('Open')],
                ['key' => 'won', 'label' => __('Won')],
                ['key' => 'lost', 'label' => __('Lost')],
                ['key' => 'rate', 'label' => __('Won of Closed')],
                ['key' => 'value', 'label' => __('Expected Value (Open and Won)'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['group' => __('Total'), 'leads' => (string) $leads->count(), 'won' => (string) $leads->where('stage', 'Won')->count(), 'lost' => (string) $leads->where('stage', 'Lost')->count()],
            decimals: self::decimals($company),
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }
}
