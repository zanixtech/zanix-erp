<?php

namespace App\Filament\App\Resources\Webhooks\RelationManagers;

use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** The last deliveries of a webhook, with retry. */
class DeliveriesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveries';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Deliveries'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label(__('When'))->dateTime(),
                TextColumn::make('event')->label(__('Event'))->badge()->color('gray'),
                TextColumn::make('payload.doctype')->label(__('Document'))
                    ->state(fn (WebhookDelivery $r) => isset($r->payload['doctype']) ? $r->payload['doctype'].' #'.$r->payload['id'] : '—'),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->color(fn (string $state) => match ($state) {
                        'succeeded' => 'success', 'failed' => 'danger', default => 'gray'
                    }),
                TextColumn::make('response_code')->label(__('HTTP'))->placeholder('—'),
                TextColumn::make('attempts')->label(__('Attempts')),
                TextColumn::make('error')->label(__('Error'))->limit(60)->placeholder('—'),
            ])
            ->recordActions([
                Action::make('retry')->label(__('Retry'))->icon('heroicon-o-arrow-path')
                    ->visible(fn (WebhookDelivery $r) => $r->status === 'failed')
                    ->action(function (WebhookDelivery $record) {
                        $record->update(['status' => 'pending', 'error' => null]);
                        DeliverWebhook::dispatch($record->id);
                        Notification::make()->success()->title(__('Delivery queued again.'))->send();
                    }),
            ]);
    }
}
