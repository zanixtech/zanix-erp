<?php

namespace App\Filament\Owner\Pages;

use App\Filament\MovedToReact;
use Filament\Pages\Dashboard;

/** The owner portal's home (spec §8.2) moved to React: /owner opens /next/owner. */
class Home extends Dashboard
{
    use MovedToReact;

    protected static function reactPath(): string
    {
        return (string) config('zanix.owner_path');
    }
}
