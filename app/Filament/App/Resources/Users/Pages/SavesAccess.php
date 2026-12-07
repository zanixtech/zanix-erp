<?php

namespace App\Filament\App\Resources\Users\Pages;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\User;
use App\Permissions\UserAccounts;
use Illuminate\Validation\ValidationException;

/** Account, roles and restrictions are saved through UserAccounts (the same as the React screen), so changes are logged. */
trait SavesAccess
{
    private function saveUser(?User $user, array $data): User
    {
        try {
            return app(UserAccounts::class)->save($user, $data);
        } catch (ValidationException $e) {
            UserResource::rethrowForFormPublic($e);
        }
    }
}
