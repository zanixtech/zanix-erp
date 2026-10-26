<?php

namespace App\Filament\App\Resources\Webhooks\Pages;

use App\Filament\App\Resources\Webhooks\WebhookResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateWebhook extends CreateRecord
{
    protected static string $resource = WebhookResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $data + ['secret' => Str::random(48)];
    }

    protected function getRedirectUrl(): string
    {
        return WebhookResource::getUrl('edit', ['record' => $this->record]); // shows the secret
    }
}
