<?php

namespace App\Filament\App\Pages\Security;

use App\Filament\MovedToReact;
use App\Models\Role;
use App\Security\SecuritySettings;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/** Company-wide security choices (spec §4.9): who must use 2FA, idle sign-out. */
class SecuritySettingsPage extends Page
{
    use MovedToReact;

    protected static ?string $slug = 'settings/security';

    protected static ?int $navigationSort = 4;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'settings.security';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Users and permissions');
    }

    public static function getNavigationLabel(): string
    {
        return __('Security settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Security settings');
    }

    public function mount(): void
    {
        $this->form->fill(SecuritySettings::current()->toArray());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('Two-factor authentication'))
                ->description(__('A code from an authenticator app (Google Authenticator, Microsoft Authenticator, Authy ...) is asked for after the password. People who must use it are asked to set it up at their next sign-in.'))
                ->schema([
                    Toggle::make('two_factor_for_admins')->label(__('Required for administrators'))
                        ->helperText(__('Strongly recommended: administrators can change everything.')),
                    Toggle::make('two_factor_for_everyone')->label(__('Required for everyone'))->live(),
                    CheckboxList::make('two_factor_roles')->label(__('Required for these roles'))
                        ->options(fn () => Role::query()->orderBy('name')->pluck('name', 'id'))
                        ->columns(3)
                        ->hidden(fn ($get) => $get('two_factor_for_everyone')),
                ]),
            Section::make(__('Sessions'))->schema([
                TextInput::make('idle_timeout_minutes')->label(__('Sign out after this many minutes without activity'))
                    ->integer()->required()->minValue(5)->maxValue(1440)->suffix(__('minutes'))
                    ->helperText(__('Between 5 and 1440 (one day). Each account can be signed in on at most :max devices at once.', ['max' => SecuritySettings::MAX_DEVICES])),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label(__('Save'))->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        try {
            SecuritySettings::change($this->form->getState());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["data.{$k}" => $m])->all());
        }

        Notification::make()->success()->title(__('Security settings saved.'))->send();
    }
}
