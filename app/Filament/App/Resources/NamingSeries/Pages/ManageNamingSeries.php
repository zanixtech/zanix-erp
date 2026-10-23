<?php

namespace App\Filament\App\Resources\NamingSeries\Pages;

use App\Filament\App\Resources\NamingSeries\NamingSeriesResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageNamingSeries extends ManageRecords
{
    protected static string $resource = NamingSeriesResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
