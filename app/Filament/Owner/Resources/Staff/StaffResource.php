<?php

namespace App\Filament\Owner\Resources\Staff;

use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Staff\Pages\CreateStaff;
use App\Filament\Owner\Resources\Staff\Pages\EditStaff;
use App\Filament\Owner\Resources\Staff\Pages\ListStaff;
use App\Filament\ResourceMovedToReact;
use App\Models\OwnerUser;
use App\Owner\Staff;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** The owner portal's own users and their roles (spec §8.7): owner, support, finance. For the owner only. Moved to React (/next/owner/staff). */
class StaffResource extends Resource
{
    use ResourceMovedToReact;

    protected static ?string $model = OwnerUser::class;

    protected static ?string $slug = 'staff';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = 9;

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/staff';
    }

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->isOwner();
    }

    public static function getModelLabel(): string
    {
        return __('staff member');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Staff');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([Section::make()->columns(2)->schema([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(140),
            TextInput::make('email')->label(__('Email'))->required()->email()->unique(ignoreRecord: true),
            TextInput::make('password')->label(__('Password'))->password()->revealable()->minLength(12)
                ->required(fn (string $operation) => $operation === 'create')->dehydrated(fn ($state) => filled($state))
                ->helperText(__('At least 12 characters. They set up two-factor sign-in the first time.')),
            Radio::make('role')->label(__('Role'))->required()->default(OwnerRole::Support->value)
                ->options(Staff::roles()),
            Toggle::make('is_active')->label(__('Can sign in'))->default(true),
        ])]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(__('Name'))->searchable(),
            TextColumn::make('email')->label(__('Email')),
            TextColumn::make('role')->label(__('Role'))->badge()->formatStateUsing(fn (OwnerRole $state) => $state->label()),
            IconColumn::make('is_active')->label(__('Can sign in'))->boolean(),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStaff::route('/'), 'create' => CreateStaff::route('/create'), 'edit' => EditStaff::route('/{record}/edit')];
    }
}
