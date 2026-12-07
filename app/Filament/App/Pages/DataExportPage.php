<?php

namespace App\Filament\App\Pages;

use App\Exports\DataExport;
use App\Filament\MovedToReact;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;

/** Settings → Export all data (spec §8.3): one ZIP with every record and file, made in the background. Works when read-only too. */
class DataExportPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.data-export';

    protected static ?string $slug = 'settings/export';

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
        return DataExport::downloadUrl($file);
    }

    public function prepare(): void
    {
        DataExport::prepare(auth()->user())->send();
    }

    /** @return list<array{name: string, size: string, made: string, url: string}> */
    public function exports(): array
    {
        return app(DataExport::class)->listed();
    }
}
