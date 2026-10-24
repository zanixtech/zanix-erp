<?php

namespace App\Attachments;

use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Files and images on records (spec §4.13): private storage per tenant,
 * a size limit per file, the customer's storage limit, and the activity log.
 */
class AttachmentService
{
    public const MAX_FILE_MB = 25;

    /** Office files, PDFs, images, text and archives; never scripts, HTML or SVG (they could run in a browser). */
    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'csv', 'txt', 'zip', 'rar', '7z'];

    public const LOGO_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    private const DISK = 'local';

    public function __construct(private readonly Permissions $permissions, private readonly AuditTrail $audit) {}

    public function store(Document $document, UploadedFile $file, ?User $user, ?string $role = null): Attachment
    {
        $docType = $document->docType();
        $this->authorize($docType, $document, $user, PermissionType::Write);

        $name = $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());
        $size = (int) $file->getSize();

        if (! in_array($extension, $role === Attachment::LOGO ? self::LOGO_EXTENSIONS : self::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => $role === Attachment::LOGO
                ? __('":name" can\'t be used as a logo. Use a PNG, JPG or WEBP image.', ['name' => $name])
                : __('":name" is a kind of file Zanix doesn\'t accept. Allowed: :types.', ['name' => $name, 'types' => implode(', ', self::ALLOWED_EXTENSIONS)])]);
        }

        if ($size > self::MAX_FILE_MB * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => __('":name" is :size; files can be at most :max MB. Make it smaller or split it.', [
                'name' => $name, 'size' => self::human($size), 'max' => self::MAX_FILE_MB,
            ])]);
        }

        if ($this->usedBytes() + $size > $this->limitBytes()) {
            throw ValidationException::withMessages(['file' => __('Not enough storage for ":name" (:size): this company uses :used of :limit. Delete files you no longer need under Settings → Storage, or ask Zanix about a bigger plan.', [
                'name' => $name, 'size' => self::human($size), 'used' => self::human($this->usedBytes()), 'limit' => self::human($this->limitBytes()),
            ])]);
        }

        $path = $file->storeAs("attachments/{$docType->name}/{$document->getKey()}", Str::uuid().'.'.$extension, self::DISK);

        return DB::transaction(function () use ($document, $docType, $path, $name, $file, $size, $role, $user) {
            if ($role) {
                Attachment::query()->where(['doc_type_id' => $docType->id, 'document_id' => $document->getKey(), 'role' => $role])->update(['role' => null]);
            }

            $attachment = Attachment::query()->create([
                'doc_type_id' => $docType->id,
                'document_id' => $document->getKey(),
                'path' => $path,
                'file_name' => mb_substr($name, 0, 250),
                'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                'size' => $size,
                'role' => $role,
                'uploaded_by' => $user?->id,
            ]);
            $this->audit->record($document, Activity::Attached, $user, ['file' => $attachment->file_name]);

            return $attachment;
        });
    }

    public function delete(Attachment $attachment, ?User $user): void
    {
        $docType = $attachment->docType()->with('fields')->firstOrFail();
        $document = Document::for($docType)->newQuery()->findOrFail($attachment->document_id);
        $this->authorize($docType, $document, $user, PermissionType::Write);

        DB::transaction(function () use ($attachment, $document, $user) {
            $attachment->delete();
            $this->audit->record($document, Activity::AttachmentRemoved, $user, ['file' => $attachment->file_name]);
        });

        Storage::disk(self::DISK)->delete($attachment->path);
    }

    /** Makes an attached image the company's logo (printed on documents). */
    public function setLogo(Attachment $attachment, ?User $user): void
    {
        $extension = strtolower(pathinfo($attachment->file_name, PATHINFO_EXTENSION));
        if ($attachment->docType->name !== 'company' || ! in_array($extension, self::LOGO_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => __('Only a PNG, JPG or WEBP image attached to a company can be its logo.')]);
        }

        $document = Document::for(DocType::named('company'))->newQuery()->findOrFail($attachment->document_id);
        $this->authorize($attachment->docType()->with('fields')->firstOrFail(), $document, $user, PermissionType::Write);

        DB::transaction(function () use ($attachment) {
            Attachment::query()->where(['doc_type_id' => $attachment->doc_type_id, 'document_id' => $attachment->document_id, 'role' => Attachment::LOGO])->update(['role' => null]);
            $attachment->update(['role' => Attachment::LOGO]);
        });
    }

    /** The logo as a data: URI, so it prints the same in the browser and in PDFs. */
    public function logoDataUri(?Company $company): ?string
    {
        if (! $company) {
            return null;
        }

        $logo = Attachment::query()
            ->where(['doc_type_id' => DocType::query()->where('name', 'company')->value('id'), 'document_id' => $company->id, 'role' => Attachment::LOGO])
            ->first();

        if (! $logo || ! Storage::disk(self::DISK)->exists($logo->path)) {
            return null;
        }

        return 'data:'.$logo->mime_type.';base64,'.base64_encode(Storage::disk(self::DISK)->get($logo->path));
    }

    /** @return Collection<int, Attachment> */
    public function for(Document $document)
    {
        return Attachment::query()->with('uploader')
            ->where(['doc_type_id' => $document->docType()->id, 'document_id' => $document->getKey()])
            ->latest('id')->get();
    }

    public function usedBytes(): int
    {
        return (int) Attachment::query()->sum('size');
    }

    public function limitBytes(): int
    {
        return (int) (tenant('storage_limit_mb') ?? 1024) * 1024 * 1024;
    }

    public static function human(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => round($bytes / 1024 ** 3, 1).' GB',
            $bytes >= 1024 ** 2 => round($bytes / 1024 ** 2, 1).' MB',
            $bytes >= 1024 => round($bytes / 1024).' KB',
            default => $bytes.' B',
        };
    }

    private function authorize(DocType $docType, Document $document, ?User $user, PermissionType $permission): void
    {
        if (! $user) {
            return;
        }

        $this->permissions->authorize($user, $docType, $permission);
        abort_unless($this->permissions->canSee($user, $docType, (int) $document->getKey()), 404);
    }
}
