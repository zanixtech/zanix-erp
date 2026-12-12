<?php

namespace App\Notices;

/**
 * How the React screens show notices (spec §3): on-screen notices wait in the
 * session until the next page shows them (HandleInertiaRequests); kept ones go
 * to the notifications table for the bell (App\Frontend\Bell).
 *
 * Kept notices are stored in the shape Filament's bell used ("format":
 * "filament"), so notifications kept before Filament was removed still read the
 * same, and Bell reads one shape only.
 */
final class SessionNoticeDisplay implements NoticeDisplay
{
    public function show(Notice $notice): void
    {
        // Like Filament: straight into the session store, which a request picks up.
        session()->push(self::SESSION_KEY, $notice->toArray());
    }

    public function stored(Notice $notice): array
    {
        return [
            'actions' => array_map(fn (array $link, int $i) => ['name' => 'link'.$i, 'label' => $link['label'], 'url' => $link['url']],
                $notice->links, array_keys($notice->links)),
            'body' => $notice->body,
            'color' => null,
            'duration' => 'persistent',
            'icon' => null,
            'iconColor' => null,
            'status' => $notice->level,
            'title' => $notice->title,
            'view' => null,
            'viewData' => [],
            'format' => 'filament',
        ];
    }
}
