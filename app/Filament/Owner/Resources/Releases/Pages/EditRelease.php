<?php

namespace App\Filament\Owner\Resources\Releases\Pages;

use App\Filament\Owner\Resources\Releases\ReleaseResource;
use Filament\Resources\Pages\EditRecord;

class EditRelease extends EditRecord
{
    protected static string $resource = ReleaseResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $data['is_mandatory'] ?? false ? $data : [...$data, 'deadline_at' => null];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
