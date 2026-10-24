<?php

namespace App\Filament\App\Resources\PrintFormats\Pages;

use App\Filament\App\Resources\PrintFormats\PrintFormatResource;
use App\Models\Document;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditPrintFormat extends EditRecord
{
    protected static string $resource = PrintFormatResource::class;

    protected function afterSave(): void
    {
        PrintFormatResource::keepOneDefault($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            // Preview with the newest record of this document type, in the user's language.
            Action::make('preview')->label(__('Save and preview'))->icon('heroicon-o-eye')->color('gray')
                ->action(function () {
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    $docType = $this->record->docType()->with('fields')->first();
                    $latest = Document::for($docType)->newQuery()->latest('id')->value('id');

                    if (! $latest) {
                        Notification::make()->warning()->title(__('Create a :doctype first, then preview this format with it.', ['doctype' => $docType->displayLabel()]))->send();

                        return;
                    }

                    $this->js('window.open('.json_encode(route('zanix.print', ['doctype' => $docType->name, 'id' => $latest, 'format' => $this->record->id])).', "_blank")');
                }),
            DeleteAction::make(),
        ];
    }
}
