<?php

namespace App\Notifications;

use App\Notices\Notice;
use Illuminate\Notifications\Notification;

/** "4 instalments are due in the next days" (spec §6.3: reminders before each due date). */
class InstalmentsDue extends Notification
{
    /** @param  list<string>  $lines  one per instalment, e.g. "Jaff Home (0750…): 100,000 on 2026-11-25, ACC-SINV-…" */
    public function __construct(private readonly string $company, private readonly array $lines) {}

    public function via(object $notifiable): array
    {
        return TelegramChannel::channelsFor($notifiable);
    }

    public function toTelegram(object $notifiable): string
    {
        return __('Zanix ERP: instalments of :company due soon:', ['company' => $this->company])."\n".implode("\n", $this->lines);
    }

    public function toDatabase(object $notifiable): array
    {
        return Notice::info(trans_choice('{1} An instalment is due soon|[2,*] :count instalments are due soon', count($this->lines), ['count' => count($this->lines)]))
            ->body(implode("\n", $this->lines))
            ->link(__('Late payers'), tenant()->url('reports/late-payers'))
            ->toDatabase();
    }
}
