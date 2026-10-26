<?php

namespace App\Notifications;

use App\Filament\App\Pages\Documents\ListDocuments;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

/** "3 cheques are due by 28 October" (spec §6.1: post-dated cheques with due-date reminders). */
class ChequesDue extends Notification
{
    /** @param  list<string>  $lines  one per cheque, e.g. "Received 125 from Jaff Home: 500,000 on 2026-10-28" */
    public function __construct(private readonly string $company, private readonly array $lines) {}

    public function via(object $notifiable): array
    {
        return TelegramChannel::channelsFor($notifiable);
    }

    public function toTelegram(object $notifiable): string
    {
        return __('Zanix ERP: cheques of :company due soon:', ['company' => $this->company])."\n".implode("\n", $this->lines);
    }

    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->warning()
            ->title(trans_choice('{1} A cheque is due soon|[2,*] :count cheques are due soon', count($this->lines), ['count' => count($this->lines)]))
            ->body(__('Deposit the cheques you received, and make sure the bank has the money for those you issued. When the bank confirms, mark each one Cleared or Bounced.')."\n".implode("\n", $this->lines))
            ->actions([Action::make('open')->label(__('Open cheques'))->button()->url(ListDocuments::getUrl(['doctype' => 'cheque']))])
            ->getDatabaseMessage();
    }
}
