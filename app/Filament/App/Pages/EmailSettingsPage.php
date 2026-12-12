<?php

namespace App\Filament\App\Pages;

use App\Filament\MovedToReact;
use App\Messaging\EmailSettings;
use App\Messaging\TestEmail;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/** Settings → Email: how this company sends email (spec §4.7). */
class EmailSettingsPage extends Page
{
    use MovedToReact;

    protected static ?string $slug = 'settings/email';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'settings.email';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Email');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Email');
    }

    public function mount(): void
    {
        $s = EmailSettings::current();
        $this->form->fill([
            'mode' => $s->mode, 'host' => $s->host, 'port' => $s->port, 'encryption' => $s->encryption,
            'username' => $s->username, 'from_address' => $s->fromAddress, 'from_name' => $s->fromName,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $own = fn (Get $get) => $get('mode') === EmailSettings::OWN;

        return $schema->statePath('data')->components([
            Section::make(__('How should this company send email?'))->schema([
                Radio::make('mode')->hiddenLabel()->required()->live()
                    ->options(collect(EmailSettings::modes())->map(fn ($m) => $m['label'])->all())
                    ->descriptions(collect(EmailSettings::modes())->map(fn ($m) => $m['description'])->all()),
            ]),
            Section::make(__('Your email account'))
                ->description(__('Your email provider gives these details (often under "SMTP" or "outgoing mail").'))
                ->visible($own)->columns(2)->schema([
                    TextInput::make('host')->label(__('Server (SMTP host)'))->placeholder('smtp.example.com')->required($own),
                    TextInput::make('port')->label(__('Port'))->integer()->required($own)->default(587),
                    Select::make('encryption')->label(__('Security'))->selectablePlaceholder(false)
                        ->options(EmailSettings::encryptions()),
                    TextInput::make('username')->label(__('User name')),
                    TextInput::make('password')->label(__('Password'))->password()->revealable()
                        ->helperText(__('Leave empty to keep the saved password. Stored encrypted.')),
                    TextInput::make('from_address')->label(__('Send from address'))->email()->required($own),
                    TextInput::make('from_name')->label(__('Send from name'))->placeholder(__('e.g. your company name')),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([
                    Action::make('save')->label(__('Save'))->submit('save'),
                    Action::make('test')->label(__('Save and send a test email to me'))->color('gray')->action('sendTest'),
                ])]),
        ]);
    }

    public function save(bool $notify = true): EmailSettings
    {
        try {
            $settings = EmailSettings::saveForm($this->form->getState());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["data.{$k}" => $m])->all());
        }

        if ($notify) {
            Notification::make()->success()->title(__('Email settings saved.'))->send();
        }

        return $settings;
    }

    public function sendTest(): void
    {
        app(TestEmail::class)->send($this->save(notify: false), auth()->user()->email)->send();
    }
}
