<?php

namespace App\Frontend;

use App\Models\OwnerUser;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The bell in the frame (spec §4.10): notices kept for someone (an export
 * that's ready, a demo reset that finished, a new device…), newest first.
 * Stored by App\Notices\SessionNoticeDisplay in the shape Filament used.
 */
final class Bell
{
    /** How many the bell lists; older ones stay until cleared. */
    public const SHOWN = 30;

    /**
     * @return array{unread: int, items: list<array{id: string, level: string, title: string, body: ?string, links: list<array{label: string, url: string}>, at: string, read: bool}>, readUrl: string, clearUrl: string}
     */
    public static function for(User|OwnerUser $person, Area $area): array
    {
        return [
            'unread' => $person->unreadNotifications()->count(),
            'items' => $person->notifications()->latest()->limit(self::SHOWN)->get()
                ->map(fn (DatabaseNotification $n) => self::item($n))->values()->all(),
            'readUrl' => $area->url('notifications/read'),
            'clearUrl' => $area->url('notifications'),
        ];
    }

    /** @return array{id: string, level: string, title: string, body: ?string, links: list<array{label: string, url: string}>, at: string, read: bool} */
    private static function item(DatabaseNotification $n): array
    {
        $data = (array) $n->data;

        return [
            'id' => (string) $n->id,
            'level' => in_array($data['status'] ?? null, ['success', 'info', 'warning', 'danger'], true) ? $data['status'] : 'info',
            'title' => (string) ($data['title'] ?? ''),
            'body' => isset($data['body']) && $data['body'] !== '' ? (string) $data['body'] : null,
            'links' => collect($data['actions'] ?? [])
                ->filter(fn ($a) => is_array($a) && filled($a['url'] ?? null) && filled($a['label'] ?? null))
                ->map(fn (array $a) => ['label' => (string) $a['label'], 'url' => (string) $a['url']])->values()->all(),
            'at' => $n->created_at?->toIso8601String() ?? '',
            'read' => $n->read_at !== null,
        ];
    }
}
