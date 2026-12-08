<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\Filament\MovedToReact;
use App\Models\OwnerUser;
use Filament\Pages\Page;

/**
 * The translation editor (spec §4.3) moved to React: /owner/translations opens
 * /next/owner/translations (App\Http\Controllers\Next\Owner\TranslationsController).
 * People write Kurdish and Arabic for every string of the product, shared by
 * all customers. Never machine-translated (spec §2).
 */
class Translations extends Page
{
    use MovedToReact;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-language';

    public static function canAccess(): bool
    {
        $user = auth('owner')->user();

        return $user instanceof OwnerUser && in_array($user->role, [OwnerRole::Owner, OwnerRole::Support], true);
    }

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/translations';
    }
}
