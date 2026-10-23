<?php

namespace App\Filament\App\Resources\Users\Pages;

use App\Filament\App\Resources\Users\UserResource;
use App\Permissions\UserManager;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateUser extends CreateRecord
{
    use SavesAccess;

    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return DB::transaction(function () use ($data) {
                $user = app(UserManager::class)->create($this->accountData($data));
                $this->saveAccess($user, $data);

                return $user;
            });
        } catch (ValidationException $e) {
            UserResource::rethrowForFormPublic($e);
        }
    }
}
