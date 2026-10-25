<?php

namespace App\Filament\Owner\Resources\Backups\Pages;

use App\Filament\Owner\Resources\Backups\BackupResource;
use Filament\Resources\Pages\ListRecords;

class ListBackups extends ListRecords
{
    protected static string $resource = BackupResource::class;
}
