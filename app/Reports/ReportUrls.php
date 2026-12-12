<?php

namespace App\Reports;

/** Where a report opens (on the React screens, spec §3), for links from the dashboard, to-dos and notifications. */
final class ReportUrls
{
    /** @param  array<string, mixed>  $filters  filled in on the report */
    public static function show(string $report, array $filters = []): string
    {
        $path = "next/reports/{$report}".($filters ? '?'.http_build_query($filters) : '');

        return tenancy()->initialized ? tenant()->url($path) : url($path);
    }
}
