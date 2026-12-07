<?php

namespace App\Filament\App\Pages\Security;

use App\Filament\MovedToReact;
use App\Messaging\TelegramBot;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;

/** Link your Telegram to the Zanix bot to get alerts there (spec §4.7). */
class TelegramPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.telegram';

    protected static ?string $slug = 'telegram';

    protected static bool $shouldRegisterNavigation = false;

    public ?string $code = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'telegram';
    }

    public function getTitle(): string|Htmlable
    {
        return __('Telegram alerts');
    }

    public function isLinked(): bool
    {
        return filled(auth()->user()->telegram_chat_id);
    }

    public function bot(): TelegramBot
    {
        return app(TelegramBot::class);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connect')->label(fn () => $this->isLinked() ? __('Connect again') : __('Connect Telegram'))
                ->icon('heroicon-o-link')
                ->visible(fn () => $this->bot()->isAvailable())
                ->action(fn () => $this->code = $this->bot()->linkCode(auth()->user())),
            Action::make('disconnect')->label(__('Disconnect'))->color('danger')->requiresConfirmation()
                ->visible(fn () => $this->isLinked())
                ->action(function () {
                    $this->bot()->unlink(auth()->user());
                    Notification::make()->success()->title(__('Telegram disconnected. Alerts now only appear in Zanix.'))->send();
                }),
        ];
    }
}
