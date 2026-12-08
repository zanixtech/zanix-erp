<?php

namespace App\Filament\Owner\Resources\Backups;

use App\Billing\Backups;
use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Backups\Pages\ListBackups;
use App\Filament\ResourceMovedToReact;
use App\Models\TenantBackup;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Number;

/** Customers' backups (spec §8.2–8.3): the final backup of a deleted customer, kept 90 days. */
class BackupResource extends Resource
{
    use ResourceMovedToReact;

    protected static ?string $model = TenantBackup::class;

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/backups';
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->isOwner();
    }

    public static function getModelLabel(): string
    {
        return __('backup');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Backups');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('tenant_name')->label(__('Customer'))->searchable()->description(fn (TenantBackup $r) => $r->subdomain),
                TextColumn::make('reason')->label(__('Why'))->formatStateUsing(fn (string $state) => match ($state) {
                    'deleted' => __('Final backup on delete'), 'update' => __('Before an update'), default => __($state)
                }),
                TextColumn::make('created_at')->label(__('Made'))->dateTime('Y-m-d H:i'),
                TextColumn::make('made_by')->label(__('By')),
                TextColumn::make('size')->label(__('Size'))->formatStateUsing(fn (int $state) => Number::fileSize($state)),
                TextColumn::make('delete_after')->label(__('Removed on'))->date(),
            ])
            ->recordActions([
                Action::make('download')->label(__('Download'))->icon('heroicon-o-arrow-down-tray')
                    ->action(fn (TenantBackup $r) => Backups::disk()->download($r->path, basename($r->path))),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListBackups::route('/')];
    }
}
