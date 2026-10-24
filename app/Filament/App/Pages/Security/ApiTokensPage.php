<?php

namespace App\Filament\App\Pages\Security;

use App\Models\User;
use App\Permissions\SecurityLog;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Laravel\Sanctum\PersonalAccessToken;

/** Personal API tokens (spec §4.13): act as you, with your permissions. */
class ApiTokensPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'api-tokens';

    protected static bool $shouldRegisterNavigation = false;

    public ?string $plainToken = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'api-tokens';
    }

    public function getTitle(): string|Htmlable
    {
        return __('API tokens');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('A token lets another program use Zanix as you, with your permissions. Keep tokens secret; revoke any you no longer use.');
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(fn () => $this->plainToken
                ? __('Your new token (shown only once; copy it now): :token', ['token' => $this->plainToken])
                : __('API address: :url · Documentation: :docs', ['url' => url('/api/v1'), 'docs' => ApiDocsPage::getUrl()]))
                ->copyable(fn () => (bool) $this->plainToken)
                ->weight(fn () => $this->plainToken ? 'bold' : null),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => PersonalAccessToken::query()->where('tokenable_type', User::class)->where('tokenable_id', $this->user()->id))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('Name')),
                TextColumn::make('created_at')->label(__('Created'))->dateTime(),
                TextColumn::make('last_used_at')->label(__('Last used'))->since()->placeholder(__('Never')),
                TextColumn::make('expires_at')->label(__('Expires'))->date()->placeholder(__('Never')),
            ])
            ->recordActions([
                Action::make('revoke')->label(__('Revoke'))->color('danger')->requiresConfirmation()
                    ->modalDescription(__('Programs using this token stop working at once.'))
                    ->action(function (PersonalAccessToken $record) {
                        $record->delete();
                        app(SecurityLog::class)->record(SecurityLog::API_TOKEN_REVOKED, ['token' => $record->name], $this->user());
                        Notification::make()->success()->title(__('Token ":name" revoked.', ['name' => $record->name]))->send();
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label(__('Create token'))->icon('heroicon-o-key')
                ->schema([
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(100)->placeholder(__('e.g. Online shop, Accounting export')),
                    Select::make('expires')->label(__('Expires'))->selectablePlaceholder(false)->default('90')
                        ->options(['30' => __('In 30 days'), '90' => __('In 90 days'), '365' => __('In a year'), 'never' => __('Never')]),
                ])
                ->action(function (array $data) {
                    $token = $this->user()->createToken($data['name'], ['*'], $data['expires'] === 'never' ? null : now()->addDays((int) $data['expires']));
                    $this->plainToken = $token->plainTextToken;
                    app(SecurityLog::class)->record(SecurityLog::API_TOKEN_CREATED, ['token' => $data['name'], 'expires' => $data['expires']], $this->user());
                }),
            Action::make('docs')->label(__('API documentation'))->color('gray')->url(fn () => ApiDocsPage::getUrl()),
        ];
    }
}
