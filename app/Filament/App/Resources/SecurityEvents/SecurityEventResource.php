<?php

namespace App\Filament\App\Resources\SecurityEvents;

use App\Filament\App\Resources\AdminOnly;
use App\Filament\App\Resources\SecurityEvents\Pages\ListSecurityEvents;
use App\Models\SecurityEvent;
use App\Permissions\SecurityLog;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Read-only security log (spec §4.9): sign-ins and permission changes. */
class SecurityEventResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = SecurityEvent::class;

    protected static ?string $slug = 'settings/security-log';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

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
                SelectFilter::make('event')->label(__('What'))->options(collect([
                    SecurityLog::ROLE_CREATED, SecurityLog::ROLE_RENAMED, SecurityLog::ROLE_DELETED, SecurityLog::ROLE_PERMISSIONS_CHANGED,
                    SecurityLog::USER_CREATED, SecurityLog::USER_ROLES_CHANGED, SecurityLog::USER_RESTRICTIONS_CHANGED,
                    SecurityLog::USER_ADMIN_CHANGED, SecurityLog::USER_ACTIVE_CHANGED, SecurityLog::USER_PASSWORD_SET,
                ])->mapWithKeys(fn ($e) => [$e => SecurityLog::describe($e)])->all()),
            ]);
    }

    /** Short readable summary of the details JSON. */
    public static function details(?array $details): string
    {
        if (! $details) {
            return '';
        }

        if (isset($details['changes']) && is_array($details['changes'])) {
            return ($details['role'] ?? '').': '.collect($details['changes'])->map(fn ($c, $docType) => $docType.' '.
                implode(' ', [...array_map(fn ($p) => "+{$p}", $c['added'] ?? []), ...array_map(fn ($p) => "−{$p}", $c['removed'] ?? [])]))->implode('; ');
        }

        return collect($details)->map(fn ($v, $k) => $k.': '.(is_array($v) ? (implode(', ', $v) ?: '—') : (is_bool($v) ? ($v ? __('yes') : __('no')) : $v)))->implode(' · ');
    }

    public static function getPages(): array
    {
        return ['index' => ListSecurityEvents::route('/')];
    }
}
