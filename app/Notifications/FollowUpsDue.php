<?php

namespace App\Notifications;

use App\Filament\App\Pages\CrmPipelinePage;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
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
        return FilamentNotification::make()
            ->info()
            ->title(trans_choice('{1} A lead to follow up today|[2,*] :count leads to follow up today', count($this->lines), ['count' => count($this->lines)]))
            ->body(implode("\n", $this->lines))
            ->actions([Action::make('pipeline')->label(__('Open the pipeline'))->button()->url(CrmPipelinePage::getUrl())])
            ->getDatabaseMessage();
    }
}
