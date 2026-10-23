<?php

namespace App\Filament\App\Resources\Users\Pages;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\DocType;
use App\Models\UserRestriction;
use App\Permissions\Permissions;
use App\Permissions\UserManager;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditUser extends EditRecord
{
    use SavesAccess;

    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['password'] = null;
        $data['roles'] = $this->record->roles()->pluck('roles.id')->all();

        foreach (DocType::query()->whereIn('name', Permissions::RESTRICTABLE)->get() as $docType) {
            $data['restrictions'][$docType->name] = UserRestriction::query()
                ->where(['user_id' => $this->record->id, 'doc_type_id' => $docType->id])->pluck('value_id')->all();
        }

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return DB::transaction(function () use ($record, $data) {
                $user = app(UserManager::class)->update($record, $this->accountData($data));
                $this->saveAccess($user, $data);

                return $user;
            });
        } catch (ValidationException $e) {
            UserResource::rethrowForFormPublic($e);
        }
    }
}
