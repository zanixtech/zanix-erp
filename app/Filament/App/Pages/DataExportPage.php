<?php

namespace App\Filament\App\Pages;

use App\Exports\DataExport;
use App\Jobs\ExportTenantData;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Number;

/** Settings → Export all data (spec §8.3): one ZIP with every record and file, made in the background. Works when read-only too. */
class DataExportPage extends Page
{
    protected string $view = 'filament.app.pages.data-export';

    protected static ?string $slug = 'settings/export';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-down-on-square-stack';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'settings.export';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Export all data');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Export all data');
    }

    public static function downloadUrl(string $file): string
    {
        return route('zanix.export.download', ['subdomain' => tenant()?->subdomain(), 'file' => $file]);
    }

    public function prepare(): void
    {
        ExportTenantData::dispatch((string) tenant()->getTenantKey(), (int) auth()->id());
        Notification::make()->success()->title(__('The export is being prepared. You\'ll get a notification with the download when it\'s ready (a few minutes for a big company).'))->send();
    }

    /** @return list<array{name: string, size: string, made: string, url: string}> */
    public function exports(): array
    {
        return array_map(fn ($e) => ['name' => $e['name'], 'size' => Number::fileSize($e['size']), 'made' => date('Y-m-d H:i', $e['made']), 'url' => self::downloadUrl($e['name'])],
            app(DataExport::class)->ready());
    }
}
