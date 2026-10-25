<?php

namespace App\Reports\Accounting;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\DatePicker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The fixed asset register (spec §6.1): each asset's cost, depreciation and book value on a date. */
class AssetRegisterReport extends AccountingReport
{
    public static function key(): string
    {
        return 'asset-register';
    }

    public function label(): string
    {
        return __('Fixed Asset Register');
    }

    public function description(): string
    {
        return __('Each fixed asset with its cost, depreciation and book value on a date.');
    }

    public function docType(): string
    {
        return 'asset';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), DatePicker::make('to_date')->label(__('As of'))->required()->live(onBlur: true)];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id'], 'to_date' => now()->toDateString()];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $date = Carbon::parse($filters['to_date'] ?? now())->toDateString();

        $assets = DB::table('assets')->join('asset_categories', 'asset_categories.id', '=', 'assets.asset_category_id')
            ->where(['assets.company_id' => $company->id, 'assets.docstatus' => 1])->where('assets.purchase_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('assets.disposal_date')->orWhere('assets.disposal_date', '>', $date))
            ->orderBy('asset_categories.category_name')->orderBy('assets.name')
            ->get(['assets.*', 'asset_categories.category_name']);
        $posted = DB::table('asset_depreciation_schedules')->whereIn('parent_id', $assets->pluck('id'))->where('parent_type', 'asset')
            ->whereNotNull('journal_entry_id')->where('schedule_date', '<=', $date)->groupBy('parent_id')->selectRaw('parent_id, sum(amount) as total')->pluck('total', 'parent_id');

        $rows = $assets->map(function ($a) use ($posted) {
            $depreciation = bcadd(bcadd((string) $a->opening_accumulated_depreciation, '0', 3), (string) ($posted[$a->id] ?? '0'), 3);

            return ['asset' => $a->name.' · '.$a->asset_name, '_url' => EditDocument::getUrl(['doctype' => 'asset', 'id' => $a->id]), 'category' => $a->category_name,
                'purchase_date' => (string) $a->purchase_date, 'location' => $a->location, 'cost' => (string) $a->gross_amount, 'depreciation' => $depreciation,
                'book_value' => bcsub((string) $a->gross_amount, $depreciation, 3)];
        })->all();
        $sum = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$key], 3), '0');

        return new ReportResult(
            columns: [
                ['key' => 'asset', 'label' => __('Asset')],
                ['key' => 'category', 'label' => __('Category')],
                ['key' => 'purchase_date', 'label' => __('Purchased'), 'type' => 'date'],
                ['key' => 'location', 'label' => __('Location')],
                ['key' => 'cost', 'label' => __('Cost'), 'type' => 'currency'],
                ['key' => 'depreciation', 'label' => __('Accumulated Depreciation'), 'type' => 'currency'],
                ['key' => 'book_value', 'label' => __('Book Value'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['asset' => __('Total'), 'cost' => $sum('cost'), 'depreciation' => $sum('depreciation'), 'book_value' => $sum('book_value')],
            decimals: self::decimals($company),
            subtitle: $company->name.' · '.__('As of :date', ['date' => $date]),
        );
    }
}
