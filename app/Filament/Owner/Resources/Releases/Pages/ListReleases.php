<?php

namespace App\Filament\Owner\Resources\Releases\Pages;

use App\Filament\Owner\Resources\Releases\ReleaseResource;
use Filament\Resources\Pages\ListRecords;

class ListReleases extends ListRecords
{
    protected static string $resource = ReleaseResource::class;
}
