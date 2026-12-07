<?php

namespace App\Http\Controllers\Next\Settings;

use App\Exports\DataExport;
use App\Frontend\ReactUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Export all data (spec §8.3): one ZIP with every record and file, made in the background. Administrators only. */
final class DataExportController
{
    public function show(DataExport $exports): Response
    {
        return Inertia::render('Settings/DataExport', [
            'intro' => __('Download everything in your Zanix: one ZIP with a CSV file for every kind of record (Excel opens them), the users (without passwords) and all attached files. It is prepared in the background; you get a notification when it is ready. Each export can be downloaded for :days days.', ['days' => DataExport::KEEP_DAYS]),
            'exports' => $exports->listed(),
            'prepareUrl' => ReactUrl::to('settings/export', absolute: false),
        ]);
    }

    public function prepare(Request $request): RedirectResponse
    {
        DataExport::prepare($request->user())->send();

        return back();
    }
}
