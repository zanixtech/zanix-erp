<?php

namespace App\Filament\App\Resources\SecurityEvents;

use App\Filament\App\Resources\AdminOnly;
use App\Filament\App\Resources\SecurityEvents\Pages\ListSecurityEvents;
use App\Filament\ResourceMovedToReact;
use App\Models\SecurityEvent;
use App\Permissions\SecurityLog;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Read-only security log (spec §4.9): sign-ins and permission changes. */
class SecurityEventResource extends Resource
{
    use AdminOnly, ResourceMovedToReact;

    protected static ?string $model = SecurityEvent::class;

    protected static ?string $slug = 'settings/security-log';

    protected static ?int $navigationSort = 3;

    public static function getModelLabel(): string
    {
        return __('security event');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Security log');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'subjectUser']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label(__('When'))->dateTime()->sortable(),
                TextColumn::make('event')->label(__('What'))->formatStateUsing(fn (string $state) => SecurityLog::describe($state)),
                TextColumn::make('user.name')->label(__('By'))->placeholder(__('System')),
                TextColumn::make('subjectUser.name')->label(__('User affected'))->placeholder('—'),
                TextColumn::make('details')->label(__('Details'))->wrap()
                    ->formatStateUsing(fn ($state, SecurityEvent $record) => self::details($record->details)),
                TextColumn::make('ip_address')->label(__('IP address'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('event')->label(__('What'))->options(collect(SecurityLog::FILTERABLE)->mapWithKeys(fn ($e) => [$e => SecurityLog::describe($e)])->all()),
            ]);
    }

    /** Short readable summary of the details JSON. */
    public static function details(?array $details): string
    {
        return SecurityLog::summary($details);
    }

    public static function getPages(): array
    {
        return ['index' => ListSecurityEvents::route('/')];
    }
}
