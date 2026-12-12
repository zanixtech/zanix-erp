<?php

namespace App\Filament\Owner\Resources\Plans\Pages;

use App\Filament\Owner\Resources\Plans\PlanResource;
use App\Owner\Plans;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreatePlan extends CreateRecord
{
    protected static string $resource = PlanResource::class;

    /** Saved through the same rules as the React screen. */
    protected function handleRecordCreation(array $data): Model
    {
        return app(Plans::class)->save(null, $data);
    }
}
