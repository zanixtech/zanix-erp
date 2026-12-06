<?php

namespace App\Notices;

/**
 * How the screens show a Notice. While Filament and React run side by side
 * (spec §3), the Filament implementation keeps the bell's stored format and
 * passes on-screen notices to whichever interface the request came from.
 */
interface NoticeDisplay
{
    /** Where on-screen notices for the React screens wait until the next page shows them. */
    public const SESSION_KEY = 'zanix.notices';

    public function show(Notice $notice): void;

    /** @return array<string, mixed> the notifications table's data column */
    public function stored(Notice $notice): array;
}
