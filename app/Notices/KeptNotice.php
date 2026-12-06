<?php

namespace App\Notices;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** A Notice kept in someone's notifications (the bell); queued, as Filament's own were. */
final class KeptNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Notice $notice) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->notice->toDatabase();
    }
}
