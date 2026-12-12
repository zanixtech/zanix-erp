<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\Filament\MovedToReact;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/** The shared demo company (spec §9.1) moved to React: /owner/demo opens /next/owner/demo. */
class DemoPage extends Page
{
    use MovedToReact;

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

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/demo';
    }
}
