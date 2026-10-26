<?php

namespace App\Notifications;

use App\Filament\App\Pages\Documents\CreateDocument;
use App\Models\FiscalYear;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

/** "Fiscal year 2026 has ended; close it" (spec §6.1: Zanix reminds the admin when it is time to close the year). */
class YearClosingDue extends Notification
{
    public function __construct(private readonly FiscalYear $year, private readonly string $company) {}

    public function via(object $notifiable): array
    {
        return TelegramChannel::channelsFor($notifiable);
    }

    public function toTelegram(object $notifiable): string
    {
        return __('Zanix ERP: fiscal year :year of :company ended on :date. When its entries are complete, close it under Accounting → Year Closing.', $this->replace());
    }

    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->info()
            ->title(__('Time to close fiscal year :year', $this->replace()))
            ->body(__('Fiscal year :year of :company ended on :date. When its entries are complete, close it: the year\'s profit or loss moves to retained earnings (or to the partners), and documents dated in the year can no longer be cancelled.', $this->replace()))
            ->actions([
                Action::make('close')->label(__('Close the year'))->button()
                    ->url(CreateDocument::getUrl(['doctype' => 'year_closing']).'?'.http_build_query(['company_id' => $this->year->company_id, 'fiscal_year_id' => $this->year->id])),
            ])
            ->getDatabaseMessage();
    }

    /** @return array<string, string> */
    private function replace(): array
    {
        return ['year' => $this->year->year_name, 'company' => $this->company, 'date' => $this->year->year_end_date->toDateString()];
    }
}
