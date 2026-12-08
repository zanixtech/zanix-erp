<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\Filament\MovedToReact;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/** The team's Learning Hub desk (spec §9.2) moved to React: /owner/learning-hub opens /next/owner/learning-hub. */
class LearningHubEditor extends Page
{
    use MovedToReact;

    protected static ?string $slug = 'learning-hub';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->managesCustomers(); // owner and support
    }

    public static function getNavigationLabel(): string
    {
        return __('Learning Hub');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Learning Hub');
    }

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/learning-hub';
    }
}
