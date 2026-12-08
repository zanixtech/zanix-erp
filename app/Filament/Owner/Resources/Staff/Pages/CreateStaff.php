<?php

namespace App\Filament\Owner\Resources\Staff\Pages;

use App\Filament\Owner\Resources\Staff\StaffResource;
use App\Owner\Staff;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateStaff extends CreateRecord
{
    protected static string $resource = StaffResource::class;

    /** Saved through the same rules as the React screen. */
    protected function handleRecordCreation(array $data): Model
    {
        return app(Staff::class)->save(null, $data);
    }
}
