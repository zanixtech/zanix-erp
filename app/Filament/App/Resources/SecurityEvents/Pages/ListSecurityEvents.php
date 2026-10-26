<?php

namespace App\Filament\App\Resources\SecurityEvents\Pages;

use App\Filament\App\Resources\SecurityEvents\SecurityEventResource;
use Filament\Resources\Pages\ListRecords;

class ListSecurityEvents extends ListRecords
{
    protected static string $resource = SecurityEventResource::class;
}
