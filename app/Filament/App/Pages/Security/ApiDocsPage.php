<?php

namespace App\Filament\App\Pages\Security;

use App\Filament\MovedToReact;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;

/** This company's API documentation, from its own metadata (spec §3). */
class ApiDocsPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.api-docs';

    protected static ?string $slug = 'api-docs';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'api-docs';
    }

    public function getTitle(): string|Htmlable
    {
        return __('API documentation');
    }
}
