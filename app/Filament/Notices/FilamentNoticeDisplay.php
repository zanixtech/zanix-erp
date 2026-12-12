<?php

namespace App\Filament\Notices;

use App\Notices\Notice;
use App\Notices\NoticeDisplay;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Notices while Filament and React run side by side (spec §3). The bell stays
 * Filament's, so kept notices are stored in its format. On-screen notices go
 * to the interface the request came from: the React screens (/next) read them
 * from the session (HandleInertiaRequests), the Filament pages get a Filament
 * notification. When the last Filament page moves, a React-only display
 * replaces this class and nothing else changes.
 */
final class FilamentNoticeDisplay implements NoticeDisplay
{
    public function show(Notice $notice): void
    {
        // Every React screen (the ERP, the owner portal, the customer portal) lives under /next.
        if (request()->is('next', 'next/*')) {
            session()->push(self::SESSION_KEY, $notice->toArray());

            return;
        }

        $this->filament($notice)->send();
    }

    public function stored(Notice $notice): array
    {
        return $this->filament($notice)->getDatabaseMessage();
    }

    private function filament(Notice $notice): Notification
    {
        $note = Notification::make()->title($notice->title)->body($notice->body)->status($notice->level);
        if ($notice->persistent) {
            $note->persistent();
        }
        if ($notice->links !== []) {
            $note->actions(array_map(fn (array $link, int $i) => Action::make('link'.$i)->label($link['label'])->button()->url($link['url']),
                $notice->links, array_keys($notice->links)));
        }

        return $note;
    }
}
