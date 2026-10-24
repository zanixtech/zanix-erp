<?php

namespace App\Filament\App\Resources\PrintFormats\Pages;

use App\Filament\App\Resources\PrintFormats\PrintFormatResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPrintFormats extends ListRecords
{
    protected static string $resource = PrintFormatResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
