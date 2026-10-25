<?php

namespace App\Filament\Owner\Resources\Staff\Pages;

use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Staff\StaffResource;
use App\Models\OwnerUser;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditStaff extends EditRecord
{
    protected static string $resource = StaffResource::class;

    /** The portal always keeps one active owner, so someone can still manage it. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $staysOwner = ($data['role'] ?? null) === OwnerRole::Owner->value && ! empty($data['is_active']);
        $otherOwners = OwnerUser::query()->where('role', OwnerRole::Owner->value)->where('is_active', true)->whereKeyNot($record->getKey())->exists();
        if ($record->role === OwnerRole::Owner && ! $staysOwner && ! $otherOwners) {
            Notification::make()->danger()->title(__(':name is the only active owner. Make someone else an owner first.', ['name' => $record->name]))->send();
            $this->halt();
        }

        return parent::handleRecordUpdate($record, $data);
    }
}
