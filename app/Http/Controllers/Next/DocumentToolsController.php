<?php

namespace App\Http\Controllers\Next;

use App\Attachments\AttachmentService;
use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\Documents\FormLayout;
use App\Jobs\SendDocumentEmail;
use App\Messaging\EmailNotConfigured;
use App\Messaging\EmailSettings;
use App\Metadata\DefaultScope;
use App\Metadata\FieldDefaults;
use App\Metadata\LinkOptions;
use App\Metadata\UserFormPreferences;
use App\Models\Attachment;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Language;
use App\Models\PrintFormat;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Notices\Notice;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Support\Digits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The tools around a document:
 * attachments and the item image or company logo (AttachmentService checks
 * type, size and the storage limit), print preferences, email and WhatsApp
 * (spec §4.7), and "My form" (spec §4.2).
 */
final class DocumentToolsController
{
    private const IMAGES = ['item' => Attachment::ITEM_IMAGE, 'company' => Attachment::LOGO];

    public function __construct(private readonly Permissions $permissions, private readonly AttachmentService $attachments) {}

    /** "Attach files": several at once; each is checked on its own. */
    public function attach(Request $request, string $subdomain, string $doctype, int $id): RedirectResponse
    {
        [$docType, $user, $document] = $this->open($request, $doctype, $id, PermissionType::Write);
        $request->validate(['files' => ['required', 'array'], 'files.*' => ['file']], ['files.required' => __('Choose at least one file to attach.')]);

        $saved = 0;
        foreach ($request->file('files') as $file) {
            try {
                $this->attachments->store($document, $file, $user);
                $saved++;
            } catch (ValidationException $e) {
                Notice::danger((string) collect($e->errors())->flatten()->first())->persistent()->send();
            }
        }
        if ($saved) {
            Notice::success(trans_choice('{1} 1 file attached.|[2,*] :count files attached.', $saved, ['count' => $saved]))->send();
        }

        return back();
    }

    public function detach(Request $request, string $subdomain, string $doctype, int $id, int $attachment): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, $id, PermissionType::Write);
        $file = $this->attachment($docType, $id, $attachment);
        $this->attachments->delete($file, $user);
        Notice::success(__(':file removed.', ['file' => $file->file_name]))->send();

        return back();
    }

    /** An attached image becomes the company's logo or the item's picture. */
    public function useAttachment(Request $request, string $subdomain, string $doctype, int $id, int $attachment): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, $id, PermissionType::Write);
        abort_unless(isset(self::IMAGES[$doctype]), 404);
        $file = $this->attachment($docType, $id, $attachment);

        try {
            $doctype === 'company' ? $this->attachments->setLogo($file, $user) : $this->attachments->setItemImage($file, $user);
        } catch (ValidationException $e) {
            Notice::danger((string) collect($e->errors())->flatten()->first())->send();

            return back();
        }
        Notice::success($doctype === 'company' ? __('Logo set. It now prints on this company\'s documents.')
            : __('Item image set. It prints on sales documents with "Show Item Images When Printed" ticked.'))->send();

        return back();
    }

    /** The picture at the top of items and companies. */
    public function image(Request $request, string $subdomain, string $doctype, int $id): RedirectResponse
    {
        [$docType, $user, $document] = $this->open($request, $doctype, $id, PermissionType::Write);
        abort_unless(isset(self::IMAGES[$doctype]), 404);
        $request->validate(['image' => ['required', 'file']], ['image.required' => __('Choose an image.')]);

        try {
            $this->attachments->store($document, $request->file('image'), $user, self::IMAGES[$doctype]);
            Notice::success($doctype === 'item' ? __('Item image set.') : __('Logo set.'))->send();
        } catch (ValidationException $e) {
            Notice::danger((string) collect($e->errors())->flatten()->first())->send();
        }

        return back();
    }

    public function removeImage(Request $request, string $subdomain, string $doctype, int $id): RedirectResponse
    {
        [$docType, $user, $document] = $this->open($request, $doctype, $id, PermissionType::Write);
        abort_unless(isset(self::IMAGES[$doctype]) && ($image = $this->attachments->image($document, self::IMAGES[$doctype])), 404);
        $this->attachments->delete($image, $user);
        Notice::success($doctype === 'item' ? __('Item image removed.') : __('Logo removed.'))->send();

        return back();
    }

    /** "Show item images" is remembered on the document, so it prints the same way next time (spec §6.2). */
    public function printImages(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        [$docType, , $document] = $this->open($request, $doctype, $id, PermissionType::Read);
        abort_unless($docType->field('print_item_images') !== null, 404);
        $document->forceFill(['print_item_images' => $request->boolean('images')])->save();

        return response()->json(['ok' => true]);
    }

    /** Email the document with its PDF, from the company's own account (spec §4.7). */
    public function email(Request $request, string $subdomain, string $doctype, int $id): RedirectResponse
    {
        [$docType, $user] = $this->open($request, $doctype, $id, PermissionType::Read);
        $data = $request->validate([
            'to' => ['required', 'array', 'min:1'], 'to.*' => ['email'],
            'cc' => ['array'], 'cc.*' => ['email'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string'],
            'format' => ['required', Rule::in(['standard', ...PrintFormat::query()->where('doc_type_id', $docType->id)->pluck('id')->map(fn ($i) => (string) $i)->all()])],
            'language' => ['required', Rule::in(Language::enabled()->pluck('code')->all())],
        ], [
            'to.required' => __('Add at least one address to send to.'),
            'to.*.email' => __('":input" is not an email address. Check it and try again.'),
            'cc.*.email' => __('":input" is not an email address. Check it and try again.'),
        ]);

        if (! EmailSettings::current()->isConfigured()) {
            Notice::warning((new EmailNotConfigured)->getMessage())->persistent()->send();

            return back();
        }

        SendDocumentEmail::dispatch($doctype, $id, array_values($data['to']), array_values($data['cc'] ?? []), $data['subject'], $data['message'],
            is_numeric($data['format']) ? (int) $data['format'] : null, $data['language'], $user->id);
        Notice::success(__('Sending… You\'ll get a notification when it has gone.'))->send();

        return back();
    }

    /**
     * "Send via WhatsApp" (spec §4.7): no WhatsApp API and no links to the document. The
     * browser gets the PDF; phones share it to WhatsApp, computers download it and open
     * WhatsApp with the number and message.
     */
    public function whatsapp(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        [$docType, $user, $document] = $this->open($request, $doctype, $id, PermissionType::Read);
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:40'],
            'message' => ['required', 'string'],
            'language' => ['required', Rule::in(Language::enabled()->pluck('code')->all())],
        ], ['phone.required' => __('Enter the phone number, with the country code.')]);
        $phone = preg_replace('/\D+/', '', Digits::normalize($data['phone']));
        if ($phone === '') {
            throw ValidationException::withMessages(['phone' => __('Enter the phone number, with the country code.')]);
        }

        app(AuditTrail::class)->record($document, Activity::SentWhatsApp, $user, ['to' => '+'.$phone]);

        return response()->json([
            'pdfUrl' => route('zanix.print', ['doctype' => $doctype, 'id' => $id, 'pdf' => 1, 'lang' => $data['language']]),
            'phone' => $phone,
            'message' => $data['message'],
            'fileName' => Str::slug($docType->displayLabel().' '.$document->title()).'.pdf',
        ]);
    }

    /** "My form" as a page of switches, for a doc type with its own form design (DocumentController::personalForm). */
    public function myFormPage(Request $request, string $subdomain, string $doctype): Response
    {
        $docType = $this->docType($doctype);
        $controller = $docType->controllerInstance();
        $parts = $controller->personalForm();
        abort_if($parts === [], 404);
        /** @var User $user */
        $user = $request->user();
        $this->authorize($user, $docType, PermissionType::Read);

        $hidden = app(UserFormPreferences::class)->hiddenFields($user, $docType);
        $own = app(FieldDefaults::class)->at($docType, DefaultScope::User, $user->id);
        $links = app(LinkOptions::class);

        return Inertia::render('Documents/MyForm', [
            'docType' => ['name' => $docType->name, 'label' => $docType->displayLabel(), 'module' => SidebarLayout::label(SidebarLayout::moduleOf($docType))],
            'parts' => array_map(fn (array $part) => ['title' => $part['title'], 'options' => array_values(array_filter(array_map(function (array $option) use ($docType, $hidden, $own, $links) {
                // Hidden for everyone by an administrator ("Customize form"): nothing to switch on.
                $first = str_contains($option['fields'][0], '.') ? null : $docType->field($option['fields'][0]);
                if ($first?->is_hidden) {
                    return null;
                }
                $start = isset($option['start']) ? $docType->field($option['start']) : null;
                $value = $start ? ($own[$start->fieldname] ?? null) : null;

                return ['key' => $option['key'], 'label' => $option['label'], 'help' => $option['help'] ?? null, 'fields' => $option['fields'], 'always' => $option['always'] ?? false, 'simple' => $option['simple'] ?? false,
                    'on' => ($option['always'] ?? false) || ! in_array($option['fields'][0], $hidden, true),
                    'start' => $start ? ['field' => ['required' => false] + FormLayout::field($start), 'value' => $value,
                        'label' => $value !== null && $start->linkTarget() ? $links->label((string) $start->linkTarget(), $value) : null] : null];
            }, $part['options'])))], $parts),
            'hidden' => $hidden,
            'company' => $user->currentCompany()?->id,
            'taxesOff' => $user->currentCompany()?->taxes_enabled === false,
        ]);
    }

    /** "My form": the optional fields this user hides, and their own default values. */
    public function myForm(Request $request, string $subdomain, string $doctype): RedirectResponse
    {
        $docType = $this->docType($doctype);
        /** @var User $user */
        $user = $request->user();
        $this->authorize($user, $docType, PermissionType::Read);

        app(UserFormPreferences::class)->setHiddenFields($user, $docType, array_values(array_filter((array) $request->input('hidden', []), 'is_string')));
        app(FieldDefaults::class)->saveForm($docType, DefaultScope::User, $user->id, (array) $request->input('defaults', []));
        Notice::success(__('Your form settings are saved.'))->send();

        return back();
    }

    /** @return array{0: DocType, 1: User, 2: Document} */
    private function open(Request $request, string $doctype, int $id, PermissionType $permission): array
    {
        $docType = $this->docType($doctype);
        /** @var User $user */
        $user = $request->user();
        $this->authorize($user, $docType, $permission);
        abort_unless($this->permissions->canSee($user, $docType, $id), 404);

        return [$docType, $user, Document::for($docType)->newQuery()->findOrFail($id)];
    }

    private function docType(string $name): DocType
    {
        $docType = DocType::query()->with('fields')->where('name', $name)->where('is_child', false)->first();
        abort_unless($docType, 404);

        return $docType;
    }

    private function authorize(User $user, DocType $docType, PermissionType $permission): void
    {
        try {
            $this->permissions->authorize($user, $docType, $permission);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }
    }

    private function attachment(DocType $docType, int $id, int $attachment): Attachment
    {
        return Attachment::query()->where(['doc_type_id' => $docType->id, 'document_id' => $id])->whereNull(['customer_note_id', 'private_detail_id'])->findOrFail($attachment);
    }
}
