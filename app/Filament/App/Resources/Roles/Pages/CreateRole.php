<?php

namespace App\Filament\App\Resources\Roles\Pages;

use App\Filament\App\Resources\Roles\RoleResource;
use App\Permissions\RoleManager;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateRole extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return DB::transaction(function () use ($data) {
                $manager = app(RoleManager::class);
                $role = $manager->create($data['name'], $data['description'] ?? null);
                $manager->setPermissions($role, $data['permissions'] ?? []);
                $manager->setControls($role, $data['max_discount'] ?? null, (bool) ($data['can_approve'] ?? false));

                return $role;
            });
        } catch (ValidationException $e) {
            RoleResource::rethrowForFormPublic($e);
        }
    }
}
