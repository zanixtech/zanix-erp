<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use App\Models\FiscalYear;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Each company chooses its own fiscal year (decided by Aga); years may not overlap. */
class FiscalYearController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $start = Carbon::parse($data['year_start_date']);
        $end = Carbon::parse($data['year_end_date']);

        if ($end->lte($start)) {
            throw ValidationException::withMessages(['year_end_date' => __('The end date must be after the start date.')]);
        }
        if ($start->copy()->addYear()->subDay()->lt($end)) {
            throw ValidationException::withMessages(['year_end_date' => __('A fiscal year can be at most one year long (until :date).', ['date' => $start->copy()->addYear()->subDay()->toDateString()])]);
        }

        $overlap = FiscalYear::query()->where('company_id', $data['company_id'])
            ->where('year_start_date', '<=', $end->toDateString())->where('year_end_date', '>=', $start->toDateString())
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->first();

        if ($overlap) {
            throw ValidationException::withMessages(['year_start_date' => __('These dates overlap fiscal year :year (:from to :to). Fiscal years of a company can\'t overlap.', [
                'year' => $overlap->year_name, 'from' => $overlap->year_start_date->toDateString(), 'to' => $overlap->year_end_date->toDateString(),
            ])]);
        }
    }
}
