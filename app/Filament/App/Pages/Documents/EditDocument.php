<?php

namespace App\Filament\App\Pages\Documents;

use App\Attachments\AttachmentService;
use App\Audit\Activity;
use App\Audit\ActivityPresenter;
use App\Audit\AuditTrail;
use App\Documents\DocumentSummary;
use App\Filament\App\Documents\DocumentForm;
use App\Filament\Forms\FilamentInputs;
use App\Filament\MovedToReact;
use App\Jobs\SendDocumentEmail;
use App\Messaging\EmailNotConfigured;
use App\Messaging\EmailSettings;
use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Metadata\FieldType;
use App\Metadata\UserFormPreferences;
use App\Models\Attachment;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Language;
use App\Models\PrintFormat;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\PrintContext;
use App\Support\Digits;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** Edit a record of any doc type, e.g. /d/company/1, and move it through its lifecycle. */
class EditDocument extends Page
{
    use InteractsWithDocType, MovedToReact {
        InteractsWithDocType::routes insteadof MovedToReact;
    }
    use ManagesMyForm;

    protected static ?string $slug = 'd/{doctype}/{id}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $id;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public int $activityLimit = 50;

    private ?Document $document = null;

    public function mount(string $doctype, int $id): void
    {
        $this->doctype = $doctype;
        $this->id = $id;
        $this->authorizeAccess(PermissionType::Read);

        // A record outside the user's restrictions doesn't exist for them.
        abort_unless(app(Permissions::class)->canSee($this->user(), $this->docType(), $id), 404);

        $this->fillForm();
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'documents.edit';
    }

    public function document(): Document
    {
        return $this->document ??= Document::for($this->docType())->newQuery()->findOrFail($this->id);
    }

    /** Drafts (and documents without a lifecycle) can be changed; submitted and cancelled ones can't. */
    public function isEditable(): bool
    {
        return $this->can(PermissionType::Write) && $this->isDraft();
    }

    private function isDraft(): bool
    {
        return ! $this->docType()->is_submittable || $this->document()->docstatus === DocStatus::Draft;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->document()->title();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (! $this->docType()->is_submittable) {
            return null;
        }

        $status = $this->document()->docstatus;
        $line = __('Status: :status', ['status' => $status->label()]);

        if ($from = $this->document()->amended_from) {
            $line .= ' · '.__('Amended from :name', ['name' => Document::for($this->docType())->newQuery()->whereKey($from)->value('name')]);
        }

        return $line;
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
            ->disabled(fn () => ! $this->isEditable())
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        $main = [
            View::make('filament.app.documents.image-header')->viewData(fn () => [
                'doctype' => $this->doctype,
                'image' => in_array($this->doctype, ['item', 'company'], true)
                    ? app(AttachmentService::class)->image($this->document(), $this->doctype === 'item' ? Attachment::ITEM_IMAGE : Attachment::LOGO)
                    : null,
                'uploadAction' => $this->getAction('uploadImage'),
                'canChange' => $this->can(PermissionType::Write),
            ])->visible(fn () => in_array($this->doctype, ['item', 'company'], true)),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([
                    Action::make('save')->label(__('Save changes'))->submit('save')->keyBindings(['mod+s'])
                        ->visible(fn () => $this->isEditable()),
                    Action::make('back')->label(__('Back to list'))->color('gray')->url(ListDocuments::getUrl(['doctype' => $this->doctype])),
                ])]),
            View::make('filament.app.documents.attachments')->viewData(fn () => [
                'attachments' => app(AttachmentService::class)->for($this->document()),
                'attachAction' => $this->getAction('attach'),
                'canChange' => $this->can(PermissionType::Write),
                'isCompany' => $this->doctype === 'company',
                'isItem' => $this->doctype === 'item',
            ]),
            View::make('filament.app.documents.activity')->viewData(fn () => [
                'activities' => ($activities = app(AuditTrail::class)->for($this->document(), $this->activityLimit + 1))->take($this->activityLimit),
                'hasMore' => $activities->count() > $this->activityLimit,
                'presenter' => app(ActivityPresenter::class),
            ]),
        ];

        // Sales and purchase documents: a panel beside the form with status, amounts, details and timestamps.
        if (! DocumentSummary::applies($this->document())) {
            return $schema->components($main);
        }

        return $schema->components([
            Grid::make(['default' => 1, 'xl' => 4])->schema([
                Group::make($main)->columnSpan(['default' => 1, 'xl' => 3]),
                View::make('filament.app.documents.summary')->viewData(fn () => ['summary' => app(DocumentSummary::class)->for($this->document())])
                    ->columnSpan(['default' => 1, 'xl' => 1]),
            ]),
        ]);
    }

    /** "Attach files": several at once; each is checked for type, size and the storage limit. */
    public function attachAction(): Action
    {
        return Action::make('attach')
            ->label(__('Attach files'))
            ->icon('heroicon-o-arrow-up-tray')
            ->size('sm')
            ->color('gray')
            ->visible(fn () => $this->can(PermissionType::Write))
            ->schema([
                FileUpload::make('files')->hiddenLabel()->multiple()->storeFiles(false)->required()
                    ->maxSize(AttachmentService::MAX_FILE_MB * 1024)
                    ->helperText(__('Up to :max MB each. Images, PDFs, Office files, text and archives.', ['max' => AttachmentService::MAX_FILE_MB])),
            ])
            ->action(function (array $data) {
                $saved = 0;
                foreach ((array) $data['files'] as $file) {
                    try {
                        app(AttachmentService::class)->store($this->document(), $file, $this->user());
                        $saved++;
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->persistent()->send();
                    }
                }
                if ($saved) {
                    Notification::make()->success()->title(trans_choice('{1} 1 file attached.|[2,*] :count files attached.', $saved, ['count' => $saved]))->send();
                }
            });
    }

    public function removeAttachment(int $id): void
    {
        $attachment = Attachment::query()->where(['doc_type_id' => $this->docType()->id, 'document_id' => $this->id])->findOrFail($id);
        app(AttachmentService::class)->delete($attachment, $this->user());
        Notification::make()->success()->title(__(':file removed.', ['file' => $attachment->file_name]))->send();
    }

    public function setLogo(int $id): void
    {
        $attachment = Attachment::query()->where(['doc_type_id' => $this->docType()->id, 'document_id' => $this->id])->findOrFail($id);

        try {
            app(AttachmentService::class)->setLogo($attachment, $this->user());
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return;
        }

        Notification::make()->success()->title(__('Logo set. It now prints on this company\'s documents.'))->send();
    }

    public function setItemImage(int $id): void
    {
        $attachment = Attachment::query()->where(['doc_type_id' => $this->docType()->id, 'document_id' => $this->id])->findOrFail($id);

        try {
            app(AttachmentService::class)->setItemImage($attachment, $this->user());
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return;
        }

        Notification::make()->success()->title(__('Item image set. It prints on sales documents with "Show Item Images When Printed" ticked.'))->send();
    }

    /** Right at the top: an upload button for items (and companies), the Zanix way to add the picture. */
    public function uploadImageAction(): Action
    {
        $role = $this->doctype === 'item' ? Attachment::ITEM_IMAGE : Attachment::LOGO;

        return Action::make('uploadImage')
            ->label(fn () => app(AttachmentService::class)->image($this->document(), $role) ? __('Change image') : ($this->doctype === 'item' ? __('Add item image') : __('Add logo')))
            ->icon('heroicon-o-photo')
            ->color('gray')
            ->size('sm')
            ->visible(fn () => $this->can(PermissionType::Write) && in_array($this->doctype, ['item', 'company'], true))
            ->schema([
                FileUpload::make('file')->hiddenLabel()->image()->imagePreviewHeight('180')->required()->storeFiles(false)
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                    ->maxSize(AttachmentService::MAX_FILE_MB * 1024)
                    ->helperText(__('PNG, JPG or WEBP. Up to :max MB.', ['max' => AttachmentService::MAX_FILE_MB])),
            ])
            ->action(function (array $data) use ($role) {
                try {
                    app(AttachmentService::class)->store($this->document(), $data['file'], $this->user(), $role);
                    Notification::make()->success()->title($this->doctype === 'item' ? __('Item image set.') : __('Logo set.'))->send();
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                }
            });
    }

    public function removeImage(): void
    {
        $role = $this->doctype === 'item' ? Attachment::ITEM_IMAGE : Attachment::LOGO;
        $image = app(AttachmentService::class)->image($this->document(), $role);
        abort_unless($image, 404);

        app(AttachmentService::class)->delete($image, $this->user());
        Notification::make()->success()->title($this->doctype === 'item' ? __('Item image removed.') : __('Logo removed.'))->send();
    }

    public function showMoreActivity(): void
    {
        $this->activityLimit += 50;
    }

    public function save(): void
    {
        $this->saveDraft();

        Notification::make()->success()->title(__('Changes saved.'))->send();
    }

    protected function getHeaderActions(): array
    {
        $what = fn () => ['doctype' => $this->docType()->displayLabel(), 'name' => $this->document()->title()];

        return [
            Action::make('submit')
                ->label(__('Submit'))
                ->icon('heroicon-o-check-badge')
                ->visible(fn () => $this->docType()->is_submittable && $this->document()->docstatus === DocStatus::Draft && $this->can(PermissionType::Submit))
                ->requiresConfirmation()
                ->modalHeading(fn () => __('Submit :doctype :name?', $what()))
                ->modalDescription(__('After submitting, it can\'t be changed. To correct it later, you cancel it and amend it.'))
                ->action(function () {
                    if ($this->can(PermissionType::Write)) {
                        $this->saveDraft();
                    }
                    $this->lifecycle(fn (DocumentService $s) => $s->submit($this->document(), $this->user()), __('Submitted.'));
                }),
            Action::make('cancelDocument')
                ->label(__('Cancel'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn () => $this->docType()->is_submittable && $this->document()->docstatus === DocStatus::Submitted && $this->can(PermissionType::Cancel))
                ->requiresConfirmation()
                ->modalHeading(fn () => __('Cancel :doctype :name?', $what()))
                ->modalDescription(__('Cancelling reverses what this document posted. The document is kept, marked as cancelled, and can be amended into a corrected copy.'))
                ->modalSubmitActionLabel(__('Yes, cancel it'))
                ->action(fn () => $this->lifecycle(fn (DocumentService $s) => $s->cancel($this->document(), $this->user()), __('Cancelled.'))),
            Action::make('amend')
                ->label(__('Amend'))
                ->icon('heroicon-o-document-duplicate')
                ->visible(fn () => $this->docType()->is_submittable && $this->document()->docstatus === DocStatus::Cancelled && $this->can(PermissionType::Create))
                ->action(function () {
                    $copy = $this->lifecycle(fn (DocumentService $s) => $s->amend($this->document(), $this->user()), __('Amended copy created as a draft.'));
                    $this->redirect(static::getUrl(['doctype' => $this->doctype, 'id' => $copy->getKey()]), navigate: true);
                }),
            Action::make('delete')
                ->label(__('Delete'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn () => $this->isDraft() && $this->can(PermissionType::Delete))
                ->requiresConfirmation()
                ->modalHeading(fn () => __('Delete :doctype :name?', $what()))
                ->action(function () {
                    $this->lifecycle(fn (DocumentService $s) => $s->delete($this->document(), $this->user()), __('Deleted.'));
                    $this->redirect(ListDocuments::getUrl(['doctype' => $this->doctype]), navigate: true);
                }),
            ...$this->docTypeActions(),
            $this->repeatAction(),
            ActionGroup::make([$this->emailAction(), $this->whatsAppAction()])
                ->label(__('Send'))->icon('heroicon-o-paper-airplane')->color('gray')->button(),
            $this->printAction(),
            $this->myFormAction(),
        ];
    }

    /** @return list<Action> buttons the doc type adds, e.g. "Receive" on a transfer in transit */
    private function docTypeActions(): array
    {
        return array_map(fn (DocumentAction $custom) => Action::make($custom->name)
            ->label($custom->label)
            ->icon($custom->icon)
            ->visible(fn () => ($custom->visible)($this->document(), $this->user()))
            ->schema(fn () => FilamentInputs::components($custom->form instanceof \Closure ? ($custom->form)($this->document()) : $custom->form))
            ->action(function (array $data) use ($custom) {
                $url = null;
                $next = $this->lifecycle(function () use ($custom, $data, &$url) {
                    $result = ($custom->handler)($this->document(), $this->user(), $data);
                    is_string($result) && $url = $result;

                    return $result instanceof Document ? $result : null;
                }, $custom->success ?: __('Done.'));
                if ($url) {
                    $this->js('window.open('.json_encode($url).', "_blank")');
                } elseif ($next && ($next->getKey() !== $this->id || $next->docType()->name !== $this->doctype)) {
                    $this->redirect(static::getUrl(['doctype' => $next->docType()->name, 'id' => $next->getKey()]), navigate: true);
                }
            }), $this->docType()->controllerInstance()->actions());
    }

    /** Opens a new recurring document that copies this one, e.g. monthly rent (spec §4.13). */
    private function repeatAction(): Action
    {
        return Action::make('repeat')
            ->label(__('Repeat'))
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(function () {
                $docType = $this->docType();
                $repeats = DocType::query()->where('name', 'auto_repeat')->first();

                return $repeats && $docType->name !== 'auto_repeat' && $docType->date_field && $docType->hasNameColumn()
                    && $this->document()->docstatus !== DocStatus::Cancelled
                    && app(Permissions::class)->can($this->user(), $repeats, PermissionType::Create);
            })
            ->url(fn () => CreateDocument::getUrl(['doctype' => 'auto_repeat']).'?'.http_build_query([
                'reference_doctype' => $this->docType()->name,
                'reference_name' => $this->document()->name,
                'frequency' => 'Monthly',
                'start_date' => Carbon::parse($this->document()->getAttribute($this->docType()->date_field) ?? now())->addMonthNoOverflow()->toDateString(),
            ]));
    }

    /** Email the document with its PDF, from the company's own account (spec §4.7). */
    private function emailAction(): Action
    {
        return Action::make('email')
            ->label(__('Email'))
            ->icon('heroicon-o-envelope')
            ->modalHeading(fn () => __('Email :name', ['name' => $this->document()->title()]))
            ->fillForm(fn () => [
                'to' => array_values(array_filter([$this->firstValueOf(FieldType::Email)])),
                'subject' => __(':doctype :name from :company', [
                    'doctype' => $this->docType()->displayLabel(),
                    'name' => $this->document()->title(),
                    'company' => $this->user()->currentCompany()?->name,
                ]),
                'message' => __("Hello,\n\nPlease find :doctype :name attached.\n\nKind regards,\n:user", [
                    'doctype' => $this->docType()->displayLabel(), 'name' => $this->document()->title(), 'user' => $this->user()->name,
                ]),
                'format' => PrintFormat::query()->where('doc_type_id', $this->docType()->id)->where('is_default', true)->value('id') ?? 'standard',
                'language' => app()->getLocale(),
            ])
            ->schema(fn () => [
                TagsInput::make('to')->label(__('To'))->required()->nestedRecursiveRules(['email'])->placeholder(__('Type an address and press Enter')),
                TagsInput::make('cc')->label(__('Cc'))->nestedRecursiveRules(['email']),
                TextInput::make('subject')->label(__('Subject'))->required()->maxLength(200),
                Textarea::make('message')->label(__('Message'))->rows(6)->required(),
                Grid::make(2)->schema([
                    Select::make('format')->label(__('Attached PDF format'))->selectablePlaceholder(false)
                        ->options(['standard' => __('Standard')] + PrintFormat::query()->where('doc_type_id', $this->docType()->id)->pluck('name', 'id')->all()),
                    Select::make('language')->label(__('PDF language'))->selectablePlaceholder(false)
                        ->options(Language::enabled()->pluck('native_name', 'code')->all()),
                ]),
            ])
            ->modalSubmitActionLabel(__('Send'))
            ->action(function (array $data) {
                if (! EmailSettings::current()->isConfigured()) {
                    Notification::make()->warning()->persistent()->title((new EmailNotConfigured)->getMessage())->send();
                    throw new Halt;
                }

                SendDocumentEmail::dispatch(
                    $this->doctype, $this->id, array_values($data['to']), array_values($data['cc'] ?? []),
                    $data['subject'], $data['message'], is_numeric($data['format']) ? (int) $data['format'] : null,
                    $data['language'], $this->user()->id,
                );

                Notification::make()->success()->title(__('Sending… You\'ll get a notification when it has gone.'))->send();
            });
    }

    /**
     * "Send via WhatsApp" (spec §4.7): no WhatsApp API and no links to the document.
     * The browser gets the PDF; phones and tablets pass it to WhatsApp through the
     * share menu, computers download it and open WhatsApp with the number and message.
     */
    private function whatsAppAction(): Action
    {
        return Action::make('whatsapp')
            ->label(__('WhatsApp'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->modalHeading(fn () => __('Send :name via WhatsApp', ['name' => $this->document()->title()]))
            ->modalDescription(__('On a phone or tablet, choose WhatsApp in the share menu. On a computer, the PDF downloads and WhatsApp opens: attach the PDF and press send.'))
            ->fillForm(fn () => [
                'phone' => $this->firstValueOf(FieldType::Phone),
                'message' => __(':doctype :name from :company', [
                    'doctype' => $this->docType()->displayLabel(), 'name' => $this->document()->title(), 'company' => $this->user()->currentCompany()?->name,
                ]),
                'language' => app()->getLocale(),
            ])
            ->schema([
                TextInput::make('phone')->label(__('Phone number (with country code)'))->tel()->required()->placeholder('+964 750 123 4567'),
                Textarea::make('message')->label(__('Message'))->rows(3)->required(),
                Select::make('language')->label(__('PDF language'))->selectablePlaceholder(false)->options(Language::enabled()->pluck('native_name', 'code')->all()),
            ])
            ->modalSubmitActionLabel(__('Send via WhatsApp'))
            ->action(function (array $data) {
                $pdfUrl = route('zanix.print', ['doctype' => $this->doctype, 'id' => $this->id, 'pdf' => 1, 'lang' => $data['language']]);
                $phone = preg_replace('/\D+/', '', Digits::normalize((string) $data['phone']));
                $file = Str::slug($this->docType()->displayLabel().' '.$this->document()->title()).'.pdf';

                app(AuditTrail::class)->record($this->document(), Activity::SentWhatsApp, $this->user(), ['to' => '+'.$phone]);
                $this->js('window.ZanixWhatsApp.send('.json_encode(['pdfUrl' => $pdfUrl, 'phone' => $phone, 'message' => $data['message'], 'fileName' => $file]).')');
            });
    }

    /** The first filled value of a field type on this document (e.g. the customer's email). */
    private function firstValueOf(FieldType $type): ?string
    {
        foreach ($this->docType()->dataFields()->where('fieldtype', $type) as $field) {
            if (filled($value = $this->document()->getAttribute($field->fieldname))) {
                return (string) $value;
            }
        }

        return null;
    }

    /** Print in any enabled language, standard or the company's own format (spec §4.6). */
    private function printAction(): Action
    {
        $formats = fn () => PrintFormat::query()->where('doc_type_id', $this->docType()->id)->orderByDesc('is_default')->orderBy('name')->get();
        $url = fn (array $data, bool $pdf) => route('zanix.print', array_filter([
            'doctype' => $this->doctype, 'id' => $this->id,
            'format' => $data['format'] ?? 'standard', 'lang' => $data['language'] ?? null, 'also' => $data['also'] ?? null,
            'images' => array_key_exists('images', $data) ? ($data['images'] ? 1 : 0) : null,
            'pdf' => $pdf ? 1 : null,
        ]));
        // Spec §4.6: the total also in a second currency, for reference (trade documents).
        $otherCurrencies = fn () => PrintContext::isTrade($this->docType())
            ? Currency::query()->where('is_enabled', true)->whereKeyNot((int) $this->document()->getAttribute('currency_id'))->orderBy('code')->pluck('code', 'code')->all()
            : [];
        // Spec §6.2: a per-print tick box for item images, overriding the saved choice just for this print.
        $hasImageField = $this->docType()->field('print_item_images') !== null;

        return Action::make('print')
            ->label(__('Print'))
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->keyBindings(['mod+p'])
            ->modalHeading(fn () => __('Print :name', ['name' => $this->document()->title()]))
            ->modalWidth('md')
            ->fillForm(fn () => [
                'format' => $formats()->firstWhere('is_default', true)?->id ?? 'standard',
                'language' => app()->getLocale(),
                'images' => (bool) $this->document()->getAttribute('print_item_images'),
            ])
            ->schema(fn () => [
                Select::make('format')->label(__('Print format'))->selectablePlaceholder(false)
                    ->options(['standard' => __('Standard')] + $formats()->pluck('name', 'id')->all()),
                Select::make('language')->label(__('Language'))->selectablePlaceholder(false)
                    ->helperText(__('Any language, whatever your screen language is.'))
                    ->options(Language::enabled()->pluck('native_name', 'code')->all()),
                Toggle::make('images')->label(__('Show item images'))
                    ->helperText(__('A small picture of each item next to its line. Items without an image print without one.'))
                    ->visible($hasImageField),
                Select::make('also')->label(__('Also show the total in'))->placeholder(__('No second currency'))
                    ->helperText(__('For reference only, at the document\'s exchange rate. Nothing saved changes.'))
                    ->options($otherCurrencies())->visible(fn () => $otherCurrencies() !== []),
            ])
            ->modalSubmitActionLabel(__('Open print view'))
            ->action(function (array $data, array $arguments) use ($url, $hasImageField) {
                // Remember the Show Item Images choice on the document, so next time this invoice prints the same way.
                if ($hasImageField && array_key_exists('images', $data) && (bool) $this->document()->getAttribute('print_item_images') !== (bool) $data['images']) {
                    $this->document()->forceFill(['print_item_images' => (bool) $data['images']])->save();
                }
                $this->js('window.open('.json_encode($url($data, (bool) ($arguments['pdf'] ?? false))).', "_blank")');
            })
            ->extraModalFooterActions(fn (Action $action) => [
                $action->makeModalSubmitAction('pdf', ['pdf' => true])->label(__('Download PDF'))->color('gray'),
            ]);
    }

    private function saveDraft(): void
    {
        try {
            $this->document = app(DocumentService::class)->update($this->document(), $this->form->getState(), $this->user());
        } catch (ValidationException $e) {
            $this->rethrowForForm($e);
        } catch (PermissionDenied $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw new Halt;
        }

        $this->fillForm();
    }

    /** Runs a lifecycle step; a refusal (e.g. "already submitted") is shown as a notification. */
    private function lifecycle(callable $step, string $success): ?Document
    {
        try {
            $result = $step(app(DocumentService::class));
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->persistent()->send();
            throw new Halt;
        } catch (PermissionDenied $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
            throw new Halt;
        }

        Notification::make()->success()->title($success)->send();

        if ($result instanceof Document && $result->getKey() === $this->id && $result->docType()->name === $this->doctype) {
            $this->document = $result;
            $this->fillForm();
        }

        return $result instanceof Document ? $result : null;
    }

    private function fillForm(): void
    {
        $data = $this->document()->attributesToArray();

        foreach ($this->docType()->tableFields() as $table) {
            $data[$table->fieldname] = app(DocumentService::class)->rows($this->document(), $table->fieldname)
                ->map->attributesToArray()->all();
        }
        $data['_translations'] = app(DataTranslations::class)->for($this->docType(), $this->document()->getKey());

        $this->form->fill($data);
    }
}
