<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\Jobs\ResetDemo;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;

/** The shared demo company (spec §9.1): where it is, when it was last reset, and Reset. */
class DemoPage extends Page
{
    protected string $view = 'filament.owner.pages.demo';

    protected static ?string $slug = 'demo';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-play';

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->managesCustomers();
    }

    public static function getNavigationLabel(): string
    {
        return __('Demo');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Demo company');
    }

    public function demo(): ?Tenant
    {
        return Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', config('zanix.demo_subdomain')))->first();
    }

    public function lastReset(): ?string
    {
        return Cache::get('zanix.demo.reset_at');
    }

    public function resetting(): bool
    {
        return (bool) Cache::get('zanix.demo.resetting');
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('reset')->label(fn () => $this->demo() ? __('Reset the demo') : __('Make the demo'))->icon('heroicon-o-arrow-path')
            ->requiresConfirmation()->disabled(fn () => $this->resetting())
            ->modalDescription(__('Everything visitors changed in the demo is replaced by fresh sample data. It takes a minute or two; you get a notification when it\'s done.'))
            ->action(function () {
                Cache::put('zanix.demo.resetting', true, now()->addMinutes(15));
                ResetDemo::dispatch((int) auth('owner')->id());
                Notification::make()->success()->title(__('Resetting the demo…'))->send();
            })];
    }
}
