<?php

namespace App\Notices;

/**
 * How the screens show a Notice: on screen now, or kept for the bell
 * (App\Notices\SessionNoticeDisplay).
 */
interface NoticeDisplay
{
    /** Where on-screen notices for the React screens wait until the next page shows them. */
    public const SESSION_KEY = 'zanix.notices';

    public function show(Notice $notice): void;

    /** @return array<string, mixed> the notifications table's data column */
    public function stored(Notice $notice): array;
}
