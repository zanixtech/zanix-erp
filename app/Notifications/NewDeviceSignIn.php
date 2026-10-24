<?php

namespace App\Notifications;

use App\Models\UserSession;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

/** "You signed in from a new device" (spec §4.9). Email follows when tenant email is set up (spec §4.7). */
class NewDeviceSignIn extends Notification
{
    public function __construct(private readonly UserSession $session) {}

    public function via(object $notifiable): array
    {
        return TelegramChannel::channelsFor($notifiable);
    }

    public function toTelegram(object $notifiable): string
    {
        return __('Zanix ERP: new sign-in to your account on :device (IP :ip) at :time. If this wasn\'t you, change your password and sign that device out.', [
            'device' => $this->session->device_label,
            'ip' => $this->session->ip_address ?? '—',
            'time' => $this->session->created_at?->format('Y-m-d H:i'),
        ]);
    }

    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->warning()
            ->title(__('New sign-in on :device', ['device' => $this->session->device_label]))
            ->body(__('Someone signed in to your account from :device (IP :ip) at :time. If this wasn\'t you, change your password now and sign out that device under "Where you\'re signed in".', [
                'device' => $this->session->device_label,
                'ip' => $this->session->ip_address ?? '—',
                'time' => $this->session->created_at?->format('Y-m-d H:i'),
            ]))
            ->getDatabaseMessage();
    }
}
