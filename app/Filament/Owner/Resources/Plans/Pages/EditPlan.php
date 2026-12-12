<?php

namespace App\Filament\Owner\Resources\Plans\Pages;

use App\Filament\Owner\Resources\Plans\PlanResource;
use App\Models\Plan;
use App\Owner\Plans;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditPlan extends EditRecord
{
    protected static string $resource = PlanResource::class;

    /** Saved through the same rules as the React screen; a changed storage limit reaches the customers already on the plan. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Plan $record */
        return app(Plans::class)->save($record, $data);
    }
}
