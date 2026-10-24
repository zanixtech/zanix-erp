<?php

namespace App\Filament\App\Pages\Documents;

use App\Filament\App\Documents\DocumentForm;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Metadata\NamingSeriesGenerator;
use App\Metadata\UserFormPreferences;
use App\Permissions\PermissionDenied;
use App\Permissions\PermissionType;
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

/** New record of any doc type, e.g. /d/company/new. */
class CreateDocument extends Page
{
    use InteractsWithDocType;
    use ManagesMyForm;

    protected static ?string $slug = 'd/{doctype}/new';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(string $doctype): void
    {
        $this->doctype = $doctype;
        $this->authorizeAccess(PermissionType::Create);
        $company = $this->user()->currentCompany();

        // Values in the address prefill the form, e.g. "Add sub-account" opens
        // /d/account/new?parent_account_id=12&root_type=Asset.
        $prefill = collect(request()->query())->only($this->docType()->dataFields()->pluck('fieldname'))->all();

        $this->form->fill(array_merge(app(FieldDefaults::class)->for($this->docType(), $this->user(), $company), $prefill));
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'documents.create';
    }

    public function getTitle(): string|Htmlable
    {
        return __('New :doctype', ['doctype' => $this->docType()->displayLabel()]);
    }

    public function getBreadcrumbs(): array
    {
        return [ListDocuments::getUrl(['doctype' => $this->doctype]) => $this->docType()->displayLabel(), __('New')];
    }

    public function form(Schema $schema): Schema
    {
        $patterns = app(NamingSeriesGenerator::class)->patternsFor($this->docType(), $this->user()->currentCompany());

        return $schema
            ->components(DocumentForm::components(
                $this->docType(),
                'create',
                app(UserFormPreferences::class)->hiddenFields($this->user(), $this->docType()),
                $patterns,
            ))
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('create')
                ->footer([Actions::make([
                    Action::make('create')->label(__('Save'))->submit('create')->keyBindings(['mod+s']),
                    Action::make('cancel')->label(__('Cancel'))->color('gray')->url(ListDocuments::getUrl(['doctype' => $this->doctype])),
                ])]),
        ]);
    }

    public function create(): void
    {
        $state = $this->form->getState();
        $pattern = $state['naming_pattern'] ?? null;
        unset($state['naming_pattern']);

        try {
            $document = app(DocumentService::class)->create($this->docType(), $state, $this->user(), $pattern);
        } catch (ValidationException $e) {
            $this->rethrowForForm($e);
        } catch (PermissionDenied $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }

        Notification::make()->success()
            ->title(__(':doctype :title saved.', ['doctype' => $this->docType()->displayLabel(), 'title' => $document->title()]))
            ->send();

        $this->redirect(EditDocument::getUrl(['doctype' => $this->doctype, 'id' => $document->getKey()]), navigate: true);
    }

    protected function getHeaderActions(): array
    {
        return [$this->myFormAction()];
    }
}
