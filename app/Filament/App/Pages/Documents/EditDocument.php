<?php

namespace App\Filament\App\Pages\Documents;

use App\Filament\App\Documents\DocumentForm;
use App\Metadata\DocumentService;
use App\Metadata\UserFormPreferences;
use App\Models\Document;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** Edit a record of any doc type, e.g. /d/company/1. */
class EditDocument extends Page
{
    use InteractsWithDocType;
    use ManagesMyForm;

    protected static ?string $slug = 'd/{doctype}/{id}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $id;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    private ?Document $document = null;

    public function mount(string $doctype, int $id): void
    {
        $this->doctype = $doctype;
        $this->id = $id;

        $this->form->fill($this->document()->attributesToArray());
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'documents.edit';
    }

    public function document(): Document
    {
        return $this->document ??= Document::for($this->docType())->newQuery()->findOrFail($this->id);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->document()->title();
    }

    public function getBreadcrumbs(): array
    {
        return [ListDocuments::getUrl(['doctype' => $this->doctype]) => $this->docType()->displayLabel(), $this->document()->title()];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components(DocumentForm::components(
                $this->docType(),
                'edit',
                app(UserFormPreferences::class)->hiddenFields($this->user(), $this->docType()),
            ))
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([
                    Action::make('save')->label(__('Save changes'))->submit('save')->keyBindings(['mod+s']),
                    Action::make('back')->label(__('Back to list'))->color('gray')->url(ListDocuments::getUrl(['doctype' => $this->doctype])),
                ])]),
        ]);
    }

    public function save(): void
    {
        try {
            $this->document = app(DocumentService::class)->update($this->document(), $this->form->getState());
        } catch (ValidationException $e) {
            $this->rethrowForForm($e);
        }

        $this->form->fill($this->document->attributesToArray());

        Notification::make()->success()->title(__('Changes saved.'))->send();
    }

    protected function getHeaderActions(): array
    {
        return [$this->myFormAction()];
    }
}
