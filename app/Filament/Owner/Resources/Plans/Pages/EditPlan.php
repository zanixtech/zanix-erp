<?php

namespace App\Filament\Owner\Resources\Plans\Pages;

use App\Filament\Owner\Resources\Plans\PlanResource;
use App\Models\Plan;
use App\Models\Tenant;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditPlan extends EditRecord
{
    protected static string $resource = PlanResource::class;

    /** A changed storage limit reaches the customers already on the plan. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Plan $record */
        $record->update($data);
        Tenant::query()->where('plan_id', $record->id)->update(['storage_limit_mb' => $record->storage_mb]);

        return $record;
    }
}
