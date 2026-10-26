<?php

namespace App\Filament\App\Resources\Webhooks\Pages;

use App\Filament\App\Resources\Webhooks\WebhookResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWebhooks extends ListRecords
{
    protected static string $resource = WebhookResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
