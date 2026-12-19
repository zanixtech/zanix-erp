<?php

namespace App\Accounting\Assets;

use App\Accounting\FiscalYears;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\FiscalYear;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Depreciation of fixed assets (spec §6.1): a schedule made when the asset is
 * submitted, and each due line posted as a depreciation journal entry
 * (expense debited, accumulated depreciation credited).
 */
class Depreciation
{
    public function __construct(private readonly DocumentService $documents) {}

    /** The asset's settings, its own or its category's. */
    public static function settings(object|array $asset): array
    {
        $asset = (object) $asset;
        $category = DB::table('asset_categories')->find($asset->asset_category_id ?? null);

        return [
            'method' => ($asset->depreciation_method ?? null) ?: $category?->depreciation_method ?: 'Straight Line',
            'life' => (int) (($asset->useful_life_months ?? null) ?: $category?->useful_life_months),
            'frequency' => (int) (($asset->frequency_months ?? null) ?: $category?->frequency_months ?: 1),
            'rate' => (string) (($asset->depreciation_rate ?? null) ?: $category?->depreciation_rate ?: '0'),
        ];
    }

    /** @return list<array{schedule_date: string, amount: string, accumulated: string}> */
    public function schedule(object|array $asset, int $decimals): array
    {
        $asset = (object) $asset;
        ['method' => $method, 'life' => $life, 'frequency' => $frequency, 'rate' => $rate] = self::settings($asset);
        $periods = intdiv($life, $frequency);
        $opening = (string) (($asset->opening_accumulated_depreciation ?? null) ?: '0');
        $floor = (string) (($asset->salvage_value ?? null) ?: '0');
        $value = bcsub((string) $asset->gross_amount, $opening, 3);
        $start = Carbon::parse($asset->available_for_use_date)->startOfDay();
        $even = $periods > 0 ? self::round(bcdiv(bcsub($value, $floor, 9), (string) $periods, 9), $decimals) : '0';
        $periodRate = bcdiv(bcmul($rate, (string) $frequency, 9), '1200', 9);

        $rows = [];
        $accumulated = $opening;
        for ($k = 1; $k <= $periods && bccomp($value, $floor, 3) > 0; $k++) {
            $left = bcsub($value, $floor, 3);
            $amount = match (true) {
                $k === $periods => self::round($left, $decimals),
                $method === 'Written Down Value' => self::round(bcmul($value, $periodRate, 9), $decimals),
                default => $even,
            };
            $amount = bccomp($amount, $left, 3) > 0 ? $left : $amount;
            $value = bcsub($value, $amount, 3);
            $accumulated = bcadd($accumulated, $amount, 3);
            $rows[] = ['schedule_date' => $start->copy()->addMonthsNoOverflow($k * $frequency)->subDay()->toDateString(), 'amount' => $amount, 'accumulated' => $accumulated];
        }

        return $rows;
    }

    public function createSchedule(Document $asset): void
    {
        $company = Company::query()->with('defaultCurrency')->findOrFail($asset->company_id);
        foreach ($this->schedule($asset->getAttributes(), (int) ($company->defaultCurrency?->fraction_digits ?? 0)) as $i => $row) {
            DB::table('asset_depreciation_schedules')->insert($row + ['parent_type' => 'asset', 'parent_id' => $asset->getKey(), 'parent_field' => 'schedule', 'idx' => $i + 1,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Posts every line due by $date that isn't posted yet; returns how many. */
    public function postDue(Document $asset, string $date): int
    {
        if ((int) $asset->docstatus->value !== 1 || $asset->status === 'Scrapped') {
            return 0;
        }
        $category = DB::table('asset_categories')->find($asset->asset_category_id);
        $posted = 0;
        foreach (DB::table('asset_depreciation_schedules')->where(['parent_type' => 'asset', 'parent_id' => $asset->getKey()])->whereNull('journal_entry_id')
            ->where('schedule_date', '<=', $date)->orderBy('schedule_date')->get() as $row) {
            $entry = $this->journal($asset, $this->postingDate((int) $asset->company_id, (string) $row->schedule_date), __('Depreciation of :asset', ['asset' => $asset->name.' '.$asset->asset_name]), [
                [$category->depreciation_expense_account_id, (string) $row->amount, '0'],
                [$category->accumulated_depreciation_account_id, '0', (string) $row->amount],
            ]);
            DB::table('asset_depreciation_schedules')->where('id', $row->id)->update(['journal_entry_id' => $entry->getKey(), 'journal_entry' => $entry->name]);
            $posted++;
        }
        $posted && $this->refresh($asset);

        return $posted;
    }

    /**
     * Where a due line is posted: on its date, or, when that year is already closed (an asset registered late), on the first
     * day of the open year that follows, as a catch-up, so it doesn't hold back the lines after it.
     */
    private function postingDate(int $companyId, string $date): string
    {
        if (! app(FiscalYears::class)->for($companyId, $date)?->is_closed) {
            return $date;
        }
        $open = FiscalYear::query()->where(['company_id' => $companyId, 'is_closed' => false])->where('year_start_date', '>', $date)->orderBy('year_start_date')->first();

        return $open ? $open->year_start_date->toDateString() : $date; // none open: the posting says what to do
    }

    /** Posts every line due by the end of the year, so closing the year counts its depreciation; returns how many. */
    public function postDueForYear(FiscalYear $year): int
    {
        $posted = 0;
        if (! DocType::query()->where('name', 'asset')->exists()) {
            return 0;
        }
        $assets = Document::for(DocType::named('asset'))->newQuery()->where(['company_id' => $year->company_id, 'docstatus' => 1])->where('status', '!=', 'Scrapped')
            ->whereIn('id', DB::table('asset_depreciation_schedules')->where('parent_type', 'asset')->whereNull('journal_entry_id')
                ->where('schedule_date', '<=', $year->year_end_date->toDateString())->select('parent_id'))->get();
        foreach ($assets as $asset) {
            $posted += $this->postDue($asset, $year->year_end_date->toDateString());
        }

        return $posted;
    }

    /** A depreciation entry was cancelled: its line is due again. A scrapping entry was cancelled: the asset is back. */
    public function unpost(Document $journal): void
    {
        $row = DB::table('asset_depreciation_schedules')->where('journal_entry_id', $journal->getKey())->first();
        if ($row) {
            DB::table('asset_depreciation_schedules')->where('id', $row->id)->update(['journal_entry_id' => null, 'journal_entry' => null]);
            $this->refresh(Document::for(DocType::named('asset'))->findOrFail($row->parent_id));
        }
        $scrapped = Document::for(DocType::named('asset'))->newQuery()->where('disposal_entry_id', $journal->getKey())->first();
        if ($scrapped) {
            $this->restore($scrapped);
        }
    }

    /** Is this journal entry one an asset's Scrap made before scrapping was linked (so cancelling it can't bring the asset back)? */
    public function isUnlinkedScrap(Document $journal): bool
    {
        if ($journal->entry_type !== 'Depreciation Entry' || DB::table('asset_depreciation_schedules')->where('journal_entry_id', $journal->getKey())->exists()) {
            return false;
        }

        // The asset scrapped that day whose Scrap made this entry (its title names it).
        return DB::table('assets')->where(['company_id' => $journal->company_id, 'status' => 'Scrapped', 'disposal_date' => $journal->posting_date->toDateString()])
            ->whereNull('disposal_entry_id')->get(['name', 'asset_name'])
            ->contains(fn ($a) => $journal->title === __('Scrapped :asset', ['asset' => $a->name.' '.$a->asset_name]));
    }

    /** Back in the books: not scrapped, and the rest of its schedule made again after the lines already posted. */
    private function restore(Document $asset): void
    {
        $company = Company::query()->with('defaultCurrency')->findOrFail($asset->company_id);
        $done = DB::table('asset_depreciation_schedules')->where(['parent_type' => 'asset', 'parent_id' => $asset->getKey()])->count();
        $rows = array_slice($this->schedule($asset->getAttributes(), (int) ($company->defaultCurrency?->fraction_digits ?? 0)), $done);
        foreach ($rows as $i => $row) {
            DB::table('asset_depreciation_schedules')->insert($row + ['parent_type' => 'asset', 'parent_id' => $asset->getKey(), 'parent_field' => 'schedule', 'idx' => $done + $i + 1,
                'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('assets')->where('id', $asset->getKey())->update(['status' => 'Submitted', 'disposal_date' => null, 'disposal_entry_id' => null]);
        $this->refresh($asset->refresh());
    }

    /** Takes the asset out of the books: depreciation up to the date, then cost and accumulated depreciation cleared, the rest a loss. */
    public function scrap(Document $asset, string $date, int $lossAccountId): Document
    {
        if ($asset->status === 'Scrapped') {
            throw ValidationException::withMessages(['status' => __(':asset is already scrapped.', ['asset' => $asset->name])]);
        }

        return DB::transaction(function () use ($asset, $date, $lossAccountId) {
            $this->postDue($asset, $date);
            $asset->refresh();
            $category = DB::table('asset_categories')->find($asset->asset_category_id);
            $accumulated = (string) $asset->accumulated_depreciation;
            $lines = [[$category->fixed_asset_account_id, '0', (string) $asset->gross_amount]];
            bccomp($accumulated, '0', 3) > 0 && $lines[] = [$category->accumulated_depreciation_account_id, $accumulated, '0'];
            bccomp((string) $asset->value_after_depreciation, '0', 3) > 0 && $lines[] = [$lossAccountId, (string) $asset->value_after_depreciation, '0'];
            $entry = $this->journal($asset, $date, __('Scrapped :asset', ['asset' => $asset->name.' '.$asset->asset_name]), $lines);

            DB::table('asset_depreciation_schedules')->where(['parent_type' => 'asset', 'parent_id' => $asset->getKey()])->whereNull('journal_entry_id')->delete();
            DB::table('assets')->where('id', $asset->getKey())->update(['status' => 'Scrapped', 'disposal_date' => $date, 'value_after_depreciation' => 0, 'disposal_entry_id' => $entry->getKey()]);

            return $asset->refresh();
        });
    }

    /** Accumulated depreciation, book value and status from the posted lines. */
    public function refresh(Document $asset): void
    {
        $posted = (string) DB::table('asset_depreciation_schedules')->where(['parent_type' => 'asset', 'parent_id' => $asset->getKey()])->whereNotNull('journal_entry_id')->sum('amount');
        $accumulated = bcadd(bcadd((string) $asset->opening_accumulated_depreciation, '0', 3), $posted, 3);
        $value = bcsub((string) $asset->gross_amount, $accumulated, 3);
        $left = DB::table('asset_depreciation_schedules')->where(['parent_type' => 'asset', 'parent_id' => $asset->getKey()])->whereNull('journal_entry_id')->exists();
        DB::table('assets')->where('id', $asset->getKey())->update(['accumulated_depreciation' => $accumulated, 'value_after_depreciation' => $value,
            'status' => match (true) {
                $asset->status === 'Scrapped' => 'Scrapped',
                ! $left => 'Fully Depreciated',
                bccomp($posted, '0', 3) > 0 => 'Partly Depreciated',
                default => 'Submitted',
            }]);
    }

    /** @param list<array{0: int, 1: string, 2: string}> $lines account, debit, credit */
    private function journal(Document $asset, string $date, string $title, array $lines): Document
    {
        $entry = $this->documents->create(DocType::named('journal_entry'), [
            'company_id' => $asset->company_id, 'posting_date' => $date, 'entry_type' => 'Depreciation Entry', 'title' => $title,
            'accounts' => array_map(fn ($l) => ['account_id' => $l[0], 'debit_in_account_currency' => $l[1], 'credit_in_account_currency' => $l[2], 'cost_center_id' => $asset->cost_center_id], $lines),
        ]);

        return $this->documents->submit($entry);
    }

    private static function round(string $value, int $decimals): string
    {
        return bcadd($value, '0.'.str_repeat('0', $decimals).'5', $decimals);
    }
}
