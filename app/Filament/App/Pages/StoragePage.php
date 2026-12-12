<?php

namespace App\Filament\App\Pages;

use App\Attachments\AttachmentService;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\MovedToReact;
use App\Models\Attachment;
use App\Models\User;
use Filament\Actions\Action;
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

/** How much of the company's storage is used, and by which files (spec §4.13). */
class StoragePage extends Page implements HasTable
{
    use InteractsWithTable, MovedToReact;

    protected static ?string $slug = 'settings/storage';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'settings.storage';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Storage');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Storage');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(app(AttachmentService::class)->usage()),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Attachment::query()->with(['docType.fields', 'uploader']))
            ->defaultSort('size', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('file_name')->label(__('File'))->searchable()->wrap()
                    ->url(fn (Attachment $r) => route('zanix.attachment', ['attachment' => $r->id]), shouldOpenInNewTab: true),
                TextColumn::make('size')->label(__('Size'))->sortable()->formatStateUsing(fn (int $state) => AttachmentService::human($state)),
                TextColumn::make('record')->label(__('Attached to'))
                    ->state(fn (Attachment $r) => $r->docType->displayLabel().' · '.($r->docType->newDocumentQuery()->find($r->document_id)?->title() ?? '#'.$r->document_id))
                    ->url(fn (Attachment $r) => EditDocument::getUrl(['doctype' => $r->docType->name, 'id' => $r->document_id])),
                TextColumn::make('uploader.name')->label(__('Uploaded by'))->placeholder(__('Zanix')),
                TextColumn::make('created_at')->label(__('When'))->date()->sortable(),
            ])
            ->recordActions([
                Action::make('remove')->label(__('Remove'))->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                    ->action(function (Attachment $record) {
                        /** @var User $user */
                        $user = auth()->user();
                        app(AttachmentService::class)->delete($record, $user);
                        Notification::make()->success()->title(__(':file removed.', ['file' => $record->file_name]))->send();
                    }),
            ]);
    }
}
