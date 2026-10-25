<?php

namespace App\Filament\App\Resources\Roles\Pages;

use App\Filament\App\Resources\Roles\RoleResource;
use App\Permissions\RoleManager;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['permissions'] = app(RoleManager::class)->matrix($this->record);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return DB::transaction(function () use ($record, $data) {
                $manager = app(RoleManager::class);
                $manager->update($record, $data['name'], $data['description'] ?? null);
                $manager->setPermissions($record, $data['permissions'] ?? []);
                $manager->setControls($record, $data['max_discount'] ?? null, (bool) ($data['can_approve'] ?? false));

                return $record;
            });
        } catch (ValidationException $e) {
            RoleResource::rethrowForFormPublic($e);
        }
    }
}
