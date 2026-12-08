<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\Filament\MovedToReact;
use App\Models\OwnerUser;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/**
 * People write how each language says amounts in words, for "total in
 * words" on prints (spec §4.6). Never machine-translated. Moved to React:
 * /owner/number-words opens /next/owner/number-words.
 */
class NumberWordsEditor extends Page
{
    use MovedToReact;

    protected static ?string $slug = 'number-words';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-hashtag';

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/number-words';
    }

    public static function canAccess(): bool
    {
        $user = auth('owner')->user();

        return $user instanceof OwnerUser && in_array($user->role, [OwnerRole::Owner, OwnerRole::Support], true);
    }

    public static function getNavigationLabel(): string
    {
        return __('Number words');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Amounts in words');
    }
}
