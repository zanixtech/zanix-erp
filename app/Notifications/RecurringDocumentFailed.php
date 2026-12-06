<?php

namespace App\Notifications;

use App\Documents\DocumentUrls;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

/** A recurring document couldn't make its copy (spec §4.13), with the reason. */
class RecurringDocumentFailed extends Notification
{
    public function __construct(private readonly int $repeatId, private readonly string $title, private readonly string $reason) {}

    public function via(object $notifiable): array
    {
        return TelegramChannel::channelsFor($notifiable);
    }

    public function toTelegram(object $notifiable): string
    {
        return __('Zanix ERP: :title — :reason', ['title' => $this->title, 'reason' => $this->reason]);
    }

    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->danger()
            ->title(__('Recurring document not copied: :title', ['title' => $this->title]))
            ->body($this->reason.' '.__('It will try again tomorrow.'))
            ->actions([Action::make('open')->label(__('Open'))->button()->url(DocumentUrls::edit('auto_repeat', $this->repeatId))])
            ->getDatabaseMessage();
    }
}
