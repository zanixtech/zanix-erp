<?php

namespace App\Filament\App\Pages\Documents;

use App\Attachments\AttachmentService;
use App\Filament\App\Documents\DocumentForm;
use App\Filament\MovedToReact;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Metadata\NamingSeriesGenerator;
use App\Metadata\UserFormPreferences;
use App\Models\Attachment;
use App\Permissions\PermissionDenied;
use App\Permissions\PermissionType;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** New record of any doc type, e.g. /d/company/new. */
class CreateDocument extends Page
{
    use InteractsWithDocType, MovedToReact {
        InteractsWithDocType::routes insteadof MovedToReact;
    }
    use ManagesMyForm;

    protected static ?string $slug = 'd/{doctype}/new';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The item image or company logo picked before the record exists; attached right after it is saved. */
    public ?TemporaryUploadedFile $pendingImage = null;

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
            View::make('filament.app.documents.image-header')->viewData(fn () => [
                'doctype' => $this->doctype,
                'image' => null,
                'pending' => $this->pendingImage,
                'uploadAction' => $this->getAction('uploadImage'),
                'canChange' => true,
            ])->visible(fn () => in_array($this->doctype, ['item', 'company'], true)),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('create')
                ->footer([Actions::make([
                    Action::make('create')->label(__('Save'))->submit('create')->keyBindings(['mod+s']),
                    Action::make('cancel')->label(__('Cancel'))->color('gray')->url(ListDocuments::getUrl(['doctype' => $this->doctype])),
                ])]),
        ]);
    }

    /** The image picked here is kept until "Save", then attached to the new record. */
    public function uploadImageAction(): Action
    {
        return Action::make('uploadImage')
            ->label(fn () => $this->pendingImage ? __('Change image') : ($this->doctype === 'item' ? __('Add item image') : __('Add logo')))
            ->icon('heroicon-o-photo')
            ->color('gray')
            ->size('sm')
            ->visible(fn () => in_array($this->doctype, ['item', 'company'], true))
            ->schema([
                FileUpload::make('file')->hiddenLabel()->image()->imagePreviewHeight('180')->required()->storeFiles(false)
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                    ->maxSize(AttachmentService::MAX_FILE_MB * 1024)
                    ->helperText(__('PNG, JPG or WEBP. Up to :max MB.', ['max' => AttachmentService::MAX_FILE_MB])),
            ])
            ->action(function (array $data) {
                $this->pendingImage = $data['file'];
                Notification::make()->success()->title(__('Picked. It is saved with the :doctype.', ['doctype' => $this->docType()->displayLabel()]))->send();
            });
    }

    public function removeImage(): void
    {
        $this->pendingImage = null;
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

        // Image chosen before the save (item image, company logo) is attached now that the record exists.
        if ($this->pendingImage && in_array($this->doctype, ['item', 'company'], true)) {
            try {
                app(AttachmentService::class)->store($document, $this->pendingImage, $this->user(),
                    $this->doctype === 'item' ? Attachment::ITEM_IMAGE : Attachment::LOGO);
            } catch (ValidationException $e) {
                Notification::make()->warning()->title(__('Saved without the image: :reason', ['reason' => collect($e->errors())->flatten()->first()]))->persistent()->send();
            }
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
