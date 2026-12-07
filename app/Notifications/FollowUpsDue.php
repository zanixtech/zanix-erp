<?php

namespace App\Notifications;

use App\Notices\Notice;
use Illuminate\Notifications\Notification;

/** "3 leads to follow up today" (spec §6.7: follow-up reminders). */
class FollowUpsDue extends Notification
{
    /** @param  list<string>  $lines  one per lead, e.g. "Sara Ahmed (Jaff Home), 0750…: send prices" */
    public function __construct(private readonly array $lines) {}

    public function via(object $notifiable): array
    {
        return TelegramChannel::channelsFor($notifiable);
    }

    public function toTelegram(object $notifiable): string
    {
        return __('Zanix ERP: leads to follow up today:')."\n".implode("\n", $this->lines);
    }

    public function toDatabase(object $notifiable): array
    {
        return Notice::info(trans_choice('{1} A lead to follow up today|[2,*] :count leads to follow up today', count($this->lines), ['count' => count($this->lines)]))
            ->body(implode("\n", $this->lines))
            ->link(__('Open the pipeline'), tenant()->url('next/crm/pipeline'))
            ->toDatabase();
    }
}
