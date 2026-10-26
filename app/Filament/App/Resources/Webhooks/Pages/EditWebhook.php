<?php

namespace App\Filament\App\Resources\Webhooks\Pages;

use App\Filament\App\Resources\Webhooks\WebhookResource;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Webhooks\UrlGuard;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Throwable;

class EditWebhook extends EditRecord
{
    protected static string $resource = WebhookResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')->label(__('Send a test'))->icon('heroicon-o-paper-airplane')->color('gray')
                ->action(function () {
                    $delivery = WebhookDelivery::query()->create(['webhook_id' => $this->record->id, 'event' => 'ping', 'payload' => [
                        'event' => 'ping', 'message' => 'Test from Zanix ERP', 'occurred_at' => now()->toIso8601String(), 'company_system' => tenant('id'),
                    ]]);

                    try {
                        (new DeliverWebhook($delivery->id))->handle(app(UrlGuard::class));
                    } catch (Throwable $e) {
                    }

                    $delivery->refresh();
                    $delivery->status === 'succeeded'
                        ? Notification::make()->success()->title(__('Test delivered (HTTP :code).', ['code' => $delivery->response_code]))->send()
                        : Notification::make()->danger()->persistent()->title(__('The test was not delivered.'))
                            ->body($delivery->error ?? __('The receiver answered HTTP :code.', ['code' => $delivery->response_code]))->send();
                }),
            DeleteAction::make(),
        ];
    }
}
