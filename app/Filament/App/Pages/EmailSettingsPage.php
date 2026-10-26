<?php

namespace App\Filament\App\Pages;

use App\Messaging\EmailNotConfigured;
use App\Messaging\EmailSettings;
use App\Messaging\TenantMailer;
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
use Illuminate\Support\Str;
use Throwable;

/** Settings → Email: how this company sends email (spec §4.7). */
class EmailSettingsPage extends Page
{
    protected static ?string $slug = 'settings/email';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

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
                Radio::make('mode')->hiddenLabel()->required()->live()->options(array_filter([
                    EmailSettings::OWN => __('From our own email account (recommended)'),
                    // Only offered when Zanix runs its own outgoing email (config zanix.platform_email).
                    EmailSettings::PLATFORM => config('zanix.platform_email') ? __('From Zanix\'s email') : null,
                    EmailSettings::NONE => __('Don\'t send email'),
                ]))->descriptions([
                    EmailSettings::OWN => __('Invoices and messages come from your address, and replies reach you.'),
                    EmailSettings::PLATFORM => __('Sent by Zanix on your behalf. Replies don\'t reach you.'),
                    EmailSettings::NONE => __('Nothing is sent; people are told email isn\'t set up.'),
                ]),
            ]),
            Section::make(__('Your email account'))
                ->description(__('Your email provider gives these details (often under "SMTP" or "outgoing mail").'))
                ->visible($own)->columns(2)->schema([
                    TextInput::make('host')->label(__('Server (SMTP host)'))->placeholder('smtp.example.com')->required($own),
                    TextInput::make('port')->label(__('Port'))->integer()->required($own)->default(587),
                    Select::make('encryption')->label(__('Security'))->selectablePlaceholder(false)
                        ->options(['tls' => 'TLS / STARTTLS (587)', 'ssl' => 'SSL (465)', 'none' => __('None')]),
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
        $state = $this->form->getState();
        $current = EmailSettings::current();

        $settings = new EmailSettings(
            mode: $state['mode'],
            host: $state['host'] ?? null,
            port: (int) ($state['port'] ?? 587),
            encryption: $state['encryption'] ?? 'tls',
            username: $state['username'] ?? null,
            password: filled($state['password'] ?? null) ? $state['password'] : $current->password,
            fromAddress: $state['from_address'] ?? null,
            fromName: $state['from_name'] ?? null,
        );
        $settings->save();

        if ($notify) {
            Notification::make()->success()->title(__('Email settings saved.'))->send();
        }

        return $settings;
    }

    public function sendTest(): void
    {
        $settings = $this->save(notify: false);
        $to = auth()->user()->email;

        try {
            app(TenantMailer::class)->mailer($settings)->raw(__('This is a test email from Zanix ERP. Your email settings work.'), fn ($m) => $m->to($to)->subject(__('Zanix ERP test email')));
        } catch (EmailNotConfigured $e) {
            Notification::make()->warning()->title($e->getMessage())->send();

            return;
        } catch (Throwable $e) {
            Notification::make()->danger()->persistent()
                ->title(__('The test email could not be sent.'))
                ->body(__('The mail server said: :reason. Check the server, port, security, user name and password.', ['reason' => Str::limit($e->getMessage(), 300)]))
                ->send();

            return;
        }

        Notification::make()->success()->title(__('Test email sent to :to. Check your inbox (and spam folder).', ['to' => $to]))->send();
    }
}
