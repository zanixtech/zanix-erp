<?php

namespace App\Accounting;

use App\Models\Company;
use App\Models\FiscalYear;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Each company chooses its own fiscal years (decided by Aga). */
class FiscalYears
{
    public function for(int $companyId, CarbonInterface|string $date): ?FiscalYear
    {
        $date = Carbon::parse($date)->toDateString();

        return FiscalYear::query()->where('company_id', $companyId)
            ->where('year_start_date', '<=', $date)->where('year_end_date', '>=', $date)->first();
    }

    /** The open fiscal year a posting dated $date belongs to, or a message saying what to do. */
    public function requireOpen(int $companyId, CarbonInterface|string $date, string $field = 'posting_date', bool $cancelling = false): FiscalYear
    {
        $year = $this->for($companyId, $date);
        $company = Company::query()->find($companyId);

        if (! $year) {
            throw ValidationException::withMessages([$field => __('No fiscal year covers :date for :company. An administrator can add it under Accounting → Fiscal Year.', [
                'date' => Carbon::parse($date)->toDateString(), 'company' => $company?->name,
            ])]);
        }

        if ($year->is_closed) {
            throw ValidationException::withMessages([$field => $cancelling
                ? __('Fiscal year :year is closed, so documents dated in it can\'t be cancelled. Correct it with a new entry dated in the open year instead.', ['year' => $year->year_name])
                : __('Fiscal year :year is closed, so nothing can be posted on :date. Date the entry in the open year.', ['year' => $year->year_name, 'date' => Carbon::parse($date)->toDateString()])]);
        }

        return $year;
    }
}
