<?php

namespace App\Http\Controllers;

use App\Attachments\AttachmentService;
use App\Models\Attachment;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Permissions\SecurityLog;
use App\Selling\CustomerPrivateDetails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads an attachment for someone who may see its record. Images and
 * PDFs open in the browser; anything else downloads. Files are never served
 * as HTML (nosniff), so an upload can't run code in the browser.
 */
class AttachmentController
{
    public function __invoke(Request $request, string $subdomain, int $attachment, Permissions $permissions, AttachmentService $attachments): Response
    {
        /** @var User $user */
        $user = $request->user();
        $file = Attachment::query()->with('docType.fields')->findOrFail($attachment);

        try {
            $permissions->authorize($user, $file->docType, PermissionType::Read);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }
        abort_unless($permissions->canSee($user, $file->docType, $file->document_id), 404);
        abort_if($file->isPrivate() && ! CustomerPrivateDetails::visibleTo($user), 404);
        abort_unless(Storage::disk('local')->exists($file->path), 404);

        $inline = $file->isImage() || $file->mime_type === 'application/pdf';

        if ($file->isPrivate()) {
            app(SecurityLog::class)->record(SecurityLog::PRIVATE_VIEWED, ['customer' => $file->docType->newDocumentQuery()->find($file->document_id)?->title(), 'file' => $file->file_name]);

            return response($attachments->contents($file), 200, [
                'Content-Type' => $inline ? $file->mime_type : 'application/octet-stream',
                'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', str_replace(['/', '\\'], '-', $file->file_name), 'file.'.(preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($file->file_name, PATHINFO_EXTENSION))) ?: 'bin')),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        return Storage::disk('local')->response($file->path, $file->file_name, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=0',
        ], $inline ? 'inline' : 'attachment');
    }
}
