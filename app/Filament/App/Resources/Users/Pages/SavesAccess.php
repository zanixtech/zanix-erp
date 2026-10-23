<?php

namespace App\Filament\App\Resources\Users\Pages;

use App\Models\DocType;
use App\Models\User;
use App\Permissions\UserManager;

/** Roles and restrictions are saved through UserManager, so changes are logged. */
trait SavesAccess
{
    private function saveAccess(User $user, array $data): void
    {
        $manager = app(UserManager::class);
        $manager->setRoles($user, array_map('intval', $data['roles'] ?? []));

        foreach ($data['restrictions'] ?? [] as $docType => $ids) {
            $manager->setRestrictions($user, DocType::named($docType), array_map('intval', (array) $ids));
        }
    }

    /** @return array<string, mixed> account fields only */
    private function accountData(array $data): array
    {
        return collect($data)->only(['name', 'email', 'password', 'locale', 'default_company_id', 'is_admin', 'is_active'])->all();
    }
}
