<?php

namespace App\Filament\Owner\Resources\Payments;

use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Payments\Pages\ListPayments;
use App\Filament\ResourceMovedToReact;
use App\Models\SubscriptionPayment;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

/** Customers' payments to Zanix (spec §8.4), for the owner and finance. Record them on the customer; a mistake is voided here. */
class PaymentResource extends Resource
{
    use ResourceMovedToReact;

    protected static ?string $model = SubscriptionPayment::class;

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/payments';
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->seesMoney();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('payment');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Payments');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('received_on', 'desc')
            ->columns([
                TextColumn::make('received_on')->label(__('Received'))->date()->sortable(),
                TextColumn::make('tenant_name')->label(__('Customer'))->searchable(),
                TextColumn::make('amount')->label(__('Amount'))->money('USD')->sortable(),
                TextColumn::make('gateway')->label(__('Paid by'))->formatStateUsing(fn (string $state) => app(Payments::class)->gateways()[$state]?->label() ?? $state),
                TextColumn::make('covers')->label(__('Pays for'))->state(fn (SubscriptionPayment $r) => $r->covers_from->toDateString().' – '.$r->covers_until->toDateString()),
                TextColumn::make('reference')->label(__('Receipt')),
                TextColumn::make('recorded_by')->label(__('Recorded by')),
                TextColumn::make('voided_at')->label(__('Voided'))->dateTime('Y-m-d')->description(fn (SubscriptionPayment $r) => $r->void_reason)->placeholder('—'),
            ])
            ->filters([TernaryFilter::make('voided')->label(__('Voided'))->nullable()->attribute('voided_at')])
            ->recordActions([
                Action::make('void')->label(__('Void'))->icon('heroicon-o-no-symbol')->color('danger')
                    ->visible(fn (SubscriptionPayment $r) => ! $r->voided_at)
                    ->schema([Textarea::make('reason')->label(__('Why'))->required()->maxLength(255)])
                    ->modalDescription(__('The payment stays listed as voided; its months come off the customer\'s paid period.'))
                    ->action(function (SubscriptionPayment $record, array $data) {
                        try {
                            app(Payments::class)->void($record, $data['reason'], auth('owner')->user()?->name);
                            Notification::make()->success()->title(__('Voided.'))->send();
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPayments::route('/')];
    }
}
