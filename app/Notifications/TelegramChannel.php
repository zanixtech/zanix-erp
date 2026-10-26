<?php

namespace App\Notifications;

use App\Messaging\TelegramBot;
use App\Models\User;
use Illuminate\Notifications\Notification;

/** Sends notifications to the user's linked Telegram chat (spec §4.7). */
class TelegramChannel
{
    public function __construct(private readonly TelegramBot $bot) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if ($notifiable instanceof User && filled($notifiable->telegram_chat_id) && method_exists($notification, 'toTelegram')) {
            $this->bot->send($notifiable->telegram_chat_id, $notification->toTelegram($notifiable));
        }
    }

    /** Channels for a user: in-app always, Telegram when linked. */
    public static function channelsFor(object $notifiable): array
    {
        return $notifiable instanceof User && filled($notifiable->telegram_chat_id) && app(TelegramBot::class)->isAvailable()
            ? ['database', self::class]
            : ['database'];
    }
}
