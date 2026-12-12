<?php

namespace App\Http\Controllers\Next\Settings;

use App\Attachments\AttachmentService;
use App\Documents\DocumentUrls;
use App\Frontend\Paged;
use App\Frontend\ReactUrl;
use App\Models\Attachment;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** How much of the company's storage is used, and by which files, largest first (spec §4.13). Administrators only. */
final class StorageController
{
    private const PER_PAGE = 50;

    public function index(Request $request, AttachmentService $attachments): Response
    {
        $search = trim($request->string('search')->toString());
        $page = Attachment::query()->with(['docType.fields', 'uploader'])
            ->when($search !== '', fn ($q) => $q->whereRaw('lower(file_name) like ?', ['%'.addcslashes(mb_strtolower($search), '%_\\').'%']))
            ->orderByDesc('size')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('Settings/Storage', [
            'usage' => $attachments->usage(),
            'search' => $search,
            'files' => Paged::of($page, fn (Attachment $a) => [
                'id' => $a->id,
                'name' => $a->file_name,
                'url' => route('zanix.attachment', ['subdomain' => tenant()->subdomain(), 'attachment' => $a->id]),
                'size' => AttachmentService::human((int) $a->size),
                'record' => $a->docType->displayLabel().' · '.($a->docType->newDocumentQuery()->find($a->document_id)?->title() ?? '#'.$a->document_id),
                'recordUrl' => DocumentUrls::edit($a->docType->name, $a->document_id),
                'uploader' => $a->uploader?->name,
                'when' => $a->created_at?->toDateString(),
                'removeUrl' => ReactUrl::to("settings/storage/{$a->id}", absolute: false),
            ]),
        ]);
    }

    public function remove(Request $request, AttachmentService $attachments, string $subdomain, int $id): RedirectResponse
    {
        $attachment = Attachment::query()->findOrFail($id);
        $attachments->delete($attachment, $request->user());
        Notice::success(__(':file removed.', ['file' => $attachment->file_name]))->send();

        return back();
    }
}
