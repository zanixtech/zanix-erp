<?php

namespace App\Filament\Owner\Resources\Releases;

use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Releases\Pages\EditRelease;
use App\Filament\Owner\Resources\Releases\Pages\ListReleases;
use App\Filament\ResourceMovedToReact;
use App\Models\Release;
use App\Owner\Releases;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

/**
 * Releases (spec §8.5): each deploy appears here unpublished. The team edits
 * the notes, marks it mandatory (with a deadline) or optional, and publishes;
 * only then do customers' administrators see it (spec §4.8). Moved to React
 * (/next/owner/releases); the rules live in App\Owner\Releases.
 */
class ReleaseResource extends Resource
{
    use ResourceMovedToReact;

    protected static ?string $model = Release::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rocket-launch';

    protected static ?int $navigationSort = 4;

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/releases';
    }

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->isOwner();
    }

    public static function getModelLabel(): string
    {
        return __('release');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Releases');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            MarkdownEditor::make('notes')->label(__('Release notes (customers see these)'))
                ->helperText(__('Say what changed in plain words for the people using Zanix. Lists and headings work.'))
                ->toolbarButtons([['bold', 'italic', 'link'], ['heading'], ['bulletList', 'orderedList'], ['undo', 'redo']]),
            Toggle::make('is_mandatory')->label(__('Mandatory'))->live()
                ->helperText(__('Mandatory updates are applied automatically at the deadline; until then customers choose when.')),
            DateTimePicker::make('deadline_at')->label(__('Deadline'))->seconds(false)->visible(fn (Get $get) => $get('is_mandatory'))
                ->required(fn (Get $get) => $get('is_mandatory'))->minDate(now())
                ->helperText(__('Customers who haven\'t updated by then are updated automatically, one at a time.')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('version')->label(__('Version'))->searchable()->weight('bold')
                    ->url(fn (Release $r) => $r->github_url, shouldOpenInNewTab: true),
                TextColumn::make('created_at')->label(__('Deployed'))->dateTime('Y-m-d H:i'),
                TextColumn::make('published_at')->label(__('Published'))->dateTime('Y-m-d H:i')->placeholder(__('Not yet'))
                    ->description(fn (Release $r) => $r->published_by),
                IconColumn::make('is_mandatory')->label(__('Mandatory'))->boolean(),
                TextColumn::make('deadline_at')->label(__('Deadline'))->dateTime('Y-m-d H:i')->placeholder('—'),
                TextColumn::make('customers')->label(__('Customers on it'))->state(fn (Release $r) => $r->tenantCount()),
                TextColumn::make('directory')->label(__('On the server'))->state(fn (Release $r) => app(Releases::class)->onServer($r) ? __('Yes') : __('Removed')),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('publish')->label(__('Publish'))->icon('heroicon-o-megaphone')->color('success')
                    ->visible(fn (Release $r) => ! $r->published_at)->requiresConfirmation()
                    ->modalDescription(fn (Release $r) => app(Releases::class)->publishQuestion($r))
                    ->action(function (Release $r) {
                        try {
                            app(Releases::class)->publish($r, auth('owner')->user()?->name);
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title((string) collect($e->errors())->flatten()->first())->send();

                            return;
                        }
                        Notification::make()->success()->title(app(Releases::class)->publishedMessage($r))->send();
                    }),
                Action::make('unpublish')->label(__('Unpublish'))->icon('heroicon-o-eye-slash')->color('gray')
                    ->visible(fn (Release $r) => (bool) $r->published_at)->requiresConfirmation()
                    ->modalDescription(__('Customers who haven\'t updated stop being offered it. Those who already did stay on it.'))
                    ->action(fn (Release $r) => app(Releases::class)->unpublish($r)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReleases::route('/'), 'edit' => EditRelease::route('/{record}/edit')];
    }
}
