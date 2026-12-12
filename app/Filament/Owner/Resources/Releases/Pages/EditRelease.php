<?php

namespace App\Filament\Owner\Resources\Releases\Pages;

use App\Filament\Owner\Resources\Releases\ReleaseResource;
use App\Models\Release;
use App\Owner\Releases;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditRelease extends EditRecord
{
    protected static string $resource = ReleaseResource::class;

    /** Saved through the same rules as the React screen; an optional release has no deadline. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Release $record */
        return app(Releases::class)->save($record, $data);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
