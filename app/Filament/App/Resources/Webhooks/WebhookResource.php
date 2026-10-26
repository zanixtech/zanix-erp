<?php

namespace App\Filament\App\Resources\Webhooks;

use App\Filament\App\Resources\Webhooks\Pages\CreateWebhook;
use App\Filament\App\Resources\Webhooks\Pages\EditWebhook;
use App\Filament\App\Resources\Webhooks\Pages\ListWebhooks;
use App\Filament\App\Resources\Webhooks\RelationManagers\DeliveriesRelationManager;
use App\Models\DocType;
use App\Models\Webhook;
use App\Webhooks\UrlGuard;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Settings → Webhooks (spec §4.13). */
class WebhookResource extends Resource
{
    protected static ?string $model = Webhook::class;

    protected static ?string $slug = 'settings/webhooks';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bolt';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getModelLabel(): string
    {
        return __('webhook');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Webhooks');
    }

    public static function eventLabels(): array
    {
        return ['created' => __('Created'), 'updated' => __('Changed'), 'submitted' => __('Submitted'), 'cancelled' => __('Cancelled'), 'deleted' => __('Deleted')];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(100)->placeholder(__('e.g. Online shop')),
                TextInput::make('url')->label(__('Address (URL)'))->required()->url()->maxLength(500)->placeholder('https://shop.example.com/zanix-hook')
                    ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                        if ($problem = app(UrlGuard::class)->problem((string) $value)) {
                            $fail($problem);
                        }
                    }),
                Select::make('doc_type_id')->label(__('Document type'))->placeholder(__('All document types'))
                    ->options(fn () => DocType::query()->where('is_child', false)->get()->mapWithKeys(fn (DocType $d) => [$d->id => $d->displayLabel()])),
                Toggle::make('is_active')->label(__('Active'))->default(true),
                CheckboxList::make('events')->label(__('Send when a document is'))->required()->columns(5)
                    ->options(self::eventLabels())->default(['created', 'updated', 'submitted', 'cancelled', 'deleted'])->columnSpanFull(),
            ]),
            Section::make(__('Signing secret'))
                ->visible(fn (?Webhook $record) => $record !== null)
                ->description(__('Each delivery has a header X-Zanix-Signature: sha256=<HMAC-SHA256 of the body with this secret>. Check it on your side to be sure the call came from Zanix.'))
                ->schema([
                    Text::make(fn (?Webhook $record) => $record?->secret ?? '')->copyable()->fontFamily('mono'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($q) => $q->with('docType'))
            ->columns([
                TextColumn::make('name')->label(__('Name')),
                TextColumn::make('url')->label(__('Address'))->limit(50),
                TextColumn::make('docType.name')->label(__('Document type'))->placeholder(__('All'))->formatStateUsing(fn ($s, Webhook $r) => $r->docType?->displayLabel()),
                TextColumn::make('events')->label(__('Events'))->badge()->color('gray')->formatStateUsing(fn (string $state) => self::eventLabels()[$state] ?? $state),
                IconColumn::make('is_active')->label(__('Active'))->boolean(),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [DeliveriesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebhooks::route('/'),
            'create' => CreateWebhook::route('/create'),
            'edit' => EditWebhook::route('/{record}/edit'),
        ];
    }
}
