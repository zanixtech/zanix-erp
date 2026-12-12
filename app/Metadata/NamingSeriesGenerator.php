<?php

namespace App\Metadata;

use App\Models\Company;
use App\Models\DocType;
use App\Models\NamingSeries;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Document numbers from naming series, per company (spec §4.2), e.g.
 * "INV-.YYYY.-.####" gives INV-2026-0001, INV-2026-0002 ...
 *
 * Pattern syntax is ERPNext's (spec §9.4): parts separated by dots; YYYY, YY,
 * MM, DD and ABBR (company abbreviation) are replaced, a run of # is the
 * counter (its length is the zero padding), anything else is literal text.
 * Each resolved prefix has its own counter, so a new year starts at 1.
 */
class NamingSeriesGenerator
{
    /** The pattern to use: the one asked for, else the company's default, else the default for all companies. */
    public function seriesFor(DocType $docType, ?Company $company, ?string $pattern = null): ?NamingSeries
    {
        $query = NamingSeries::query()
            ->where('doc_type_id', $docType->id)
            ->where(fn ($q) => $q->whereNull('company_id')->when($company, fn ($q) => $q->orWhere('company_id', $company->id)));

        if ($pattern !== null) {
            return $query->where('pattern', $pattern)->first();
        }

        return $query->orderByRaw('company_id is null')->orderByDesc('is_default')->orderBy('id')->first();
    }

    /** @return list<string> patterns the user can choose from */
    public function patternsFor(DocType $docType, ?Company $company): array
    {
        return NamingSeries::query()
            ->where('doc_type_id', $docType->id)
            ->where(fn ($q) => $q->whereNull('company_id')->when($company, fn ($q) => $q->orWhere('company_id', $company->id)))
            ->orderByRaw('company_id is null')->orderByDesc('is_default')->orderBy('id')
            ->pluck('pattern')->all();
    }

    /** Takes the next number. Call inside the transaction that saves the document. */
    public function next(DocType $docType, ?Company $company, ?CarbonInterface $date = null, ?string $pattern = null): string
    {
        $series = $this->seriesFor($docType, $company, $pattern);

        if (! $series) {
            throw ValidationException::withMessages([
                'name' => $pattern
                    ? __('The numbering pattern ":pattern" is not set up for :doctype. Choose one from the list.', ['pattern' => $pattern, 'doctype' => $docType->displayLabel()])
                    : __('No numbering pattern is set up for :doctype:company. An administrator can add one under Settings → Naming series.', [
                        'doctype' => $docType->displayLabel(),
                        'company' => $company ? ' '.__('in :company', ['company' => $company->name]) : '',
                    ]),
            ]);
        }

        [$prefix, $digits, $suffix] = $this->resolve($series->pattern, $date ?? now(), $company);

        $current = DB::selectOne(
            'insert into naming_series_counters (prefix, current) values (?, 1)
             on conflict (prefix) do update set current = naming_series_counters.current + 1
             returning current',
            [$prefix],
        )->current;

        return $prefix.str_pad((string) $current, $digits, '0', STR_PAD_LEFT).$suffix;
    }

    /** @return array{0: string, 1: int, 2: string} prefix, counter digits, suffix */
    public function resolve(string $pattern, CarbonInterface $date, ?Company $company): array
    {
        $prefix = $suffix = '';
        $digits = null;

        foreach (explode('.', $pattern) as $part) {
            if ($part !== '' && trim($part, '#') === '') {
                if ($digits !== null) {
                    throw new \InvalidArgumentException("Naming pattern \"{$pattern}\" has more than one counter (#).");
                }
                $digits = strlen($part);

                continue;
            }

            $value = match ($part) {
                'YYYY' => $date->format('Y'),
                'YY' => $date->format('y'),
                'MM' => $date->format('m'),
                'DD' => $date->format('d'),
                'ABBR' => $company?->abbreviation ?? '',
                default => $part,
            };

            $digits === null ? $prefix .= $value : $suffix .= $value;
        }

        if ($digits === null) {
            throw new \InvalidArgumentException("Naming pattern \"{$pattern}\" needs a counter, for example \".####\".");
        }

        return [$prefix, $digits, $suffix];
    }

    /** How the first number of a pattern looks today, e.g. "INV-2026-0001"; "—" for a pattern that doesn't work. */
    public function example(string $pattern, ?Company $company): string
    {
        try {
            [$prefix, $digits, $suffix] = $this->resolve($pattern, now(), $company);
        } catch (\InvalidArgumentException) {
            return '—';
        }

        return $prefix.str_pad('1', $digits, '0', STR_PAD_LEFT).$suffix;
    }

    public static function help(): string
    {
        return __('Parts are separated by dots: YYYY, YY, MM, DD, ABBR (company abbreviation) and #### (the counter).');
    }

    /** Validates a pattern typed by an administrator; returns an error message or null. */
    public function patternError(string $pattern): ?string
    {
        try {
            $this->resolve($pattern, now(), null);
        } catch (\InvalidArgumentException) {
            return __('A pattern needs exactly one counter: a run of # separated by dots, for example "INV-.YYYY.-.####" (gives INV-2026-0001).');
        }

        return null;
    }
}
