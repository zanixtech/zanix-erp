<?php

namespace App\Http\Controllers\Next;

use App\Attachments\AttachmentService;
use App\Audit\ActivityPresenter;
use App\Audit\AuditTrail;
use App\Documents\DocumentSummary;
use App\Documents\FormLayout;
use App\I18n\NumberWords;
use App\Metadata\DefaultScope;
use App\Metadata\DocStatus;
use App\Metadata\FieldDefaults;
use App\Metadata\FieldType;
use App\Metadata\UserFormPreferences;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Language;
use App\Models\PrintFormat;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\PrintContext;
use App\Selling\CustomerNotes;
use App\Selling\CustomerOverview;
use App\Selling\CustomerPrivateDetails;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What surrounds a document's form: its picture (items, companies), attachments, activity, the summary
 * beside trade documents, print, email and WhatsApp, Repeat, "My form" and
 * the languages for per-language values. Read only; the changes go through
 * DocumentToolsController.
 */
final class DocumentExtras
{
    public const ACTIVITY_PAGE = 50;

    /** Doc types with a picture at the top, and its role. */
    private const IMAGES = ['item' => Attachment::ITEM_IMAGE, 'company' => Attachment::LOGO];

    public function __construct(private readonly Permissions $permissions) {}

    /** @return array<string, mixed> */
    public function forNew(DocType $docType, User $user): array
    {
        return [
            'image' => isset(self::IMAGES[$docType->name]) ? $this->image($docType, null, true) : null,
            'myForm' => $this->myForm($docType, $user),
            'languages' => $this->languages($docType),
        ];
    }

    /** @return array<string, mixed> */
    public function forDocument(DocType $docType, User $user, Document $document, int $activityLimit): array
    {
        $canWrite = $this->permissions->can($user, $docType, PermissionType::Write);
        $activities = app(AuditTrail::class)->for($document, $activityLimit + 1);
        $presenter = app(ActivityPresenter::class);

        return [
            'image' => isset(self::IMAGES[$docType->name]) ? $this->image($docType, $document, $canWrite) : null,
            'totals' => $this->totals($docType, $document),
            'attachments' => [
                'files' => app(AttachmentService::class)->for($document)->map(fn (Attachment $file) => [
                    'id' => $file->id,
                    'name' => $file->file_name,
                    'url' => route('zanix.attachment', ['attachment' => $file->id]),
                    'size' => AttachmentService::human((int) $file->size),
                    'by' => $file->uploader?->name ?? __('Zanix'),
                    'when' => $file->created_at?->diffForHumans(),
                    'isImage' => $file->isImage(),
                    'role' => match ($file->role) {
                        Attachment::LOGO => __('Logo'),
                        Attachment::ITEM_IMAGE => __('Item image'),
                        default => null,
                    },
                    // Companies use an attached image as their logo, items as their picture.
                    'use' => $canWrite && $file->isImage() && $file->role !== (self::IMAGES[$docType->name] ?? null) && isset(self::IMAGES[$docType->name])
                        ? ($docType->name === 'company' ? __('Use as logo') : __('Use as item image')) : null,
                    'confirmRemove' => __('Remove :file? This can\'t be undone.', ['file' => $file->file_name]),
                ])->values()->all(),
                'canChange' => $canWrite,
                'hint' => $docType->name === 'item' && $canWrite && ! app(AttachmentService::class)->image($document, Attachment::ITEM_IMAGE)
                    ? __('To give this item a picture, attach a PNG, JPG or WEBP image and click "Use as item image".') : null,
                'help' => __('Up to :max MB each. Images, PDFs, Office files, text and archives.', ['max' => AttachmentService::MAX_FILE_MB]),
            ],
            'activity' => [
                'items' => $activities->take($activityLimit)->map(fn ($activity) => [
                    'lines' => $presenter->lines($activity),
                    'when' => $activity->created_at->diffForHumans(),
                    'at' => $activity->created_at->format('Y-m-d H:i:s'),
                ])->values()->all(),
                'more' => $activities->count() > $activityLimit ? $activityLimit + self::ACTIVITY_PAGE : null,
            ],
            'overview' => $docType->name === 'customer' ? app(CustomerOverview::class)->for($document, $user) : null,
            'notes' => $docType->name === 'customer' ? app(CustomerNotes::class)->for($document, $user) + ['private' => app(CustomerPrivateDetails::class)->for($document, $user)] : null,
            'summary' => DocumentSummary::applies($document) ? app(DocumentSummary::class)->for($document) : null,
            'print' => $this->print($docType, $document),
            'send' => $this->send($docType, $user, $document),
            'repeatUrl' => $this->repeatUrl($docType, $user, $document),
            'myForm' => $this->myForm($docType, $user),
            'languages' => $this->languages($docType),
        ];
    }

    private function image(DocType $docType, ?Document $document, bool $canChange): array
    {
        $image = $document ? app(AttachmentService::class)->image($document, self::IMAGES[$docType->name]) : null;
        $isItem = $docType->name === 'item';

        return [
            'title' => $isItem ? __('Item image') : __('Company logo'),
            'url' => $image ? route('zanix.attachment', ['attachment' => $image->id]) : null,
            'about' => $image ? $image->file_name.' · '.AttachmentService::human((int) $image->size)
                : ($isItem ? __('Add a picture for this item. It prints on sales documents whose "Show Item Images When Printed" is ticked.')
                    : __('Printed at the top of your documents and PDFs.')),
            'add' => $image ? __('Change image') : ($isItem ? __('Add item image') : __('Add logo')),
            'confirmRemove' => __('Remove this image? This can\'t be undone.'),
            'help' => __('PNG, JPG or WEBP. Up to :max MB.', ['max' => AttachmentService::MAX_FILE_MB]),
            'canChange' => $canChange,
            'pending' => $document === null ? __('saved when you click Save') : null,
        ];
    }

    /** Print in any enabled language, standard or the company's own format (spec §4.6). */
    private function print(DocType $docType, Document $document): array
    {
        $formats = PrintFormat::query()->where('doc_type_id', $docType->id)->orderByDesc('is_default')->orderBy('name')->get();

        return [
            'url' => route('zanix.print', ['doctype' => $docType->name, 'id' => $document->getKey()]),
            'formats' => [['value' => 'standard', 'label' => __('Standard')], ...$formats->map(fn (PrintFormat $f) => ['value' => (string) $f->id, 'label' => $f->name])->all()],
            'format' => (string) ($formats->firstWhere('is_default', true)?->id ?? 'standard'),
            // Spec §6.2: a per-print tick box for item images, remembered on the document.
            'images' => $docType->field('print_item_images') !== null ? (bool) $document->getAttribute('print_item_images') : null,
            // Spec §4.6: the total also in a second currency, for reference (trade documents).
            'currencies' => PrintContext::isTrade($docType)
                ? Currency::query()->where('is_enabled', true)->whereKeyNot((int) $document->getAttribute('currency_id'))->orderBy('code')->pluck('code')->all()
                : [],
        ];
    }

    /** Email and WhatsApp, filled in (spec §4.7). */
    private function send(DocType $docType, User $user, Document $document): array
    {
        $what = ['doctype' => $docType->displayLabel(), 'name' => $document->title(), 'company' => $user->currentCompany()?->name];

        return [
            'email' => [
                'to' => array_values(array_filter([$this->firstValueOf($docType, $document, FieldType::Email)])),
                'subject' => __(':doctype :name from :company', $what),
                'message' => __("Hello,\n\nPlease find :doctype :name attached.\n\nKind regards,\n:user", $what + ['user' => $user->name]),
                'formats' => [['value' => 'standard', 'label' => __('Standard')],
                    ...PrintFormat::query()->where('doc_type_id', $docType->id)->get()->map(fn (PrintFormat $f) => ['value' => (string) $f->id, 'label' => $f->name])->all()],
                'format' => (string) (PrintFormat::query()->where('doc_type_id', $docType->id)->where('is_default', true)->value('id') ?? 'standard'),
            ],
            'whatsapp' => [
                'phone' => $this->firstValueOf($docType, $document, FieldType::Phone) ?? $this->customerPhone($document),
                'message' => __(':doctype :name from :company', $what),
                'about' => __('On a phone or tablet, choose WhatsApp in the share menu. On a computer, the PDF downloads and WhatsApp opens: attach the PDF and press send.'),
            ],
        ];
    }

    /** The customer's own number, as WhatsApp needs it: a local 0750 … is written with Iraq's code. Shown before sending. */
    private function customerPhone(Document $document): ?string
    {
        $id = $document->getAttribute('customer_id');
        $phone = $id ? (string) DB::table('customers')->where('id', $id)->value('phone') : '';

        return $phone === '' ? null : preg_replace('/^0(?=[1-9])/', '+964', $phone);
    }

    /** Opens a new recurring document that copies this one, e.g. monthly rent (spec §4.13). */
    private function repeatUrl(DocType $docType, User $user, Document $document): ?string
    {
        $repeats = DocType::byName('auto_repeat');
        if (! $repeats || $docType->name === 'auto_repeat' || ! $docType->date_field || ! $docType->hasNameColumn()
            || $document->docstatus === DocStatus::Cancelled || ! $this->permissions->can($user, $repeats, PermissionType::Create)) {
            return null;
        }

        return '/next/d/auto_repeat/new?'.http_build_query([
            'reference_doctype' => $docType->name,
            'reference_name' => $document->name,
            'frequency' => 'Monthly',
            'start_date' => Carbon::parse($document->getAttribute($docType->date_field) ?? now())->addMonthNoOverflow()->toDateString(),
        ]);
    }

    /** "My form": optional fields the user hides, and their own defaults (spec §4.2). */
    private function myForm(DocType $docType, User $user): array
    {
        $fields = $docType->dataFields();

        return [
            'hideable' => $fields->filter(fn (DocField $f) => $f->canBeHidden() && ! $f->is_hidden)
                ->map(fn (DocField $f) => ['value' => $f->fieldname, 'label' => $f->displayLabel()])->values()->all(),
            'hidden' => app(UserFormPreferences::class)->hiddenFields($user, $docType),
            'fields' => $fields->reject(fn (DocField $f) => $f->is_read_only || $f->fieldtype === FieldType::Password)
                ->map(fn (DocField $f) => ['required' => false] + FormLayout::field($f))->values()->all(),
            'defaults' => app(FieldDefaults::class)->at($docType, DefaultScope::User, $user->id),
        ];
    }

    /** The enabled languages, for values typed per language (spec §4.3). */
    private function languages(DocType $docType): array
    {
        return $docType->dataFields()->contains('is_translatable', true)
            ? Language::enabled()->map(fn (Language $l) => ['code' => $l->code, 'name' => $l->native_name, 'dir' => $l->direction])->values()->all()
            : [];
    }

    private function firstValueOf(DocType $docType, Document $document, FieldType $type): ?string
    {
        foreach ($docType->dataFields()->where('fieldtype', $type) as $field) {
            if (filled($value = $document->getAttribute($field->fieldname))) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * The total's field, currency and words, for the totals of a document being viewed
     * (as on the printed invoice: "IQD Zero only.").
     *
     * @return array{field: string, currency: string|null, inWords: string|null}|null
     */
    private function totals(DocType $docType, Document $document): ?array
    {
        if (! $docType->total_field) {
            return null;
        }
        $currency = ($docType->field('currency_id') && $document->getAttribute('currency_id') ? Currency::query()->find($document->getAttribute('currency_id')) : null)
            ?? ($docType->field('company_id') && $document->getAttribute('company_id') ? Company::query()->find($document->getAttribute('company_id'))?->defaultCurrency : null);
        $total = $document->getAttribute($docType->total_field);

        return [
            'field' => $docType->total_field,
            'currency' => $currency?->code,
            'inWords' => filled($total) ? app(NumberWords::class)->spell((string) $total, app()->getLocale(), $currency) : null,
        ];
    }
}
