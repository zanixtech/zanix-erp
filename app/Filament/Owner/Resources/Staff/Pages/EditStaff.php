<?php

namespace App\Filament\Owner\Resources\Staff\Pages;

use App\Filament\Owner\Resources\Staff\StaffResource;
use App\Models\OwnerUser;
use App\Owner\Staff;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditStaff extends EditRecord
{
    protected static string $resource = StaffResource::class;

    /** Saved through the same rules as the React screen; the portal always keeps one active owner, so someone can still manage it. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var OwnerUser $record */
        try {
            return app(Staff::class)->save($record, $data);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title((string) collect($e->errors())->flatten()->first())->send();
            $this->halt();
        }
    }
}
