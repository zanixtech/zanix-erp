<?php

namespace App\Filament\App\Resources\PrintFormats\Pages;

use App\Filament\App\Resources\PrintFormats\PrintFormatResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePrintFormat extends CreateRecord
{
    protected static string $resource = PrintFormatResource::class;

    protected function afterCreate(): void
    {
        PrintFormatResource::keepOneDefault($this->record);
    }
}
