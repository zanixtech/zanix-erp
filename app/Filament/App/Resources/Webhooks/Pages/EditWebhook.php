<?php

namespace App\Filament\App\Resources\Webhooks\Pages;

use App\Filament\App\Resources\Webhooks\WebhookResource;
use App\Webhooks\WebhookPing;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditWebhook extends EditRecord
{
    protected static string $resource = WebhookResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')->label(__('Send a test'))->icon('heroicon-o-paper-airplane')->color('gray')
                ->action(fn () => app(WebhookPing::class)->send($this->record)->send()),
            DeleteAction::make(),
        ];
    }
}
