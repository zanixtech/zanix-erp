<?php

namespace App\Metadata\AutoRepeat;

use Illuminate\Support\Carbon;

/**
 * Dates of a recurring document: the start date plus whole steps, so a
 * monthly copy that starts on the 31st falls on the last day of shorter
 * months and returns to the 31st after.
 */
final class Schedule
{
    public static function occurrence(object $repeat, int $k): string
    {
        $start = Carbon::parse($repeat->start_date);

        $date = match ($repeat->frequency) {
            'Daily' => $start->addDays($k),
            'Weekly' => $start->addWeeks($k),
            'Quarterly' => $start->addMonthsNoOverflow(3 * $k),
            'Half-yearly' => $start->addMonthsNoOverflow(6 * $k),
            'Yearly' => $start->addYearsNoOverflow($k),
            default => $start->addMonthsNoOverflow($k),
        };

        return $date->toDateString();
    }

    /** The first scheduled date after $date. */
    public static function after(object $repeat, string $date): string
    {
        for ($k = 0; ($d = self::occurrence($repeat, $k)) <= $date; $k++) {
            // walk forward
        }

        return $d;
    }

    /** The first scheduled date on or after $date. */
    public static function firstOnOrAfter(object $repeat, string $date): string
    {
        for ($k = 0; ($d = self::occurrence($repeat, $k)) < $date; $k++) {
            // walk forward
        }

        return $d;
    }
}
