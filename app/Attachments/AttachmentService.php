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

    public const DISK = 'local';

    /** Side of the square copy of an item image used for printing, in pixels. */
    public const THUMBNAIL = 240;

    public function __construct(private readonly Permissions $permissions, private readonly AuditTrail $audit) {}

    public function store(Document $document, UploadedFile $file, ?User $user, ?string $role = null): Attachment
    {
        $docType = $document->docType();
        $this->authorize($docType, $document, $user, PermissionType::Write);

        $name = $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());
        $size = (int) $file->getSize();

        $asImage = in_array($role, [Attachment::LOGO, Attachment::ITEM_IMAGE], true);
        if (! in_array($extension, $asImage ? self::LOGO_EXTENSIONS : self::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => $asImage
                ? __('":name" can\'t be used as :what. Use a PNG, JPG or WEBP image.', ['name' => $name, 'what' => $role === Attachment::LOGO ? __('a logo') : __('an item image')])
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

        Storage::disk(self::DISK)->delete([$attachment->path, self::thumbnailPath($attachment)]);
    }

    /** Makes an attached image the company's logo (printed on documents). */
    public function setLogo(Attachment $attachment, ?User $user): void
    {
        $this->mark($attachment, Attachment::LOGO, 'company', $user, __('Only a PNG, JPG or WEBP image attached to a company can be its logo.'));
    }

    /** Makes an attached image the item's image (spec §6.2), printed on selling documents that ask for it. */
    public function setItemImage(Attachment $attachment, ?User $user): void
    {
        $this->mark($attachment, Attachment::ITEM_IMAGE, 'item', $user, __('Only a PNG, JPG or WEBP image attached to an item can be its image.'));
    }

    /** The current image on a record, by role ('logo' or 'item_image'); null when none. */
    public function image(Document $document, string $role): ?Attachment
    {
        return Attachment::query()->where(['doc_type_id' => $document->docType()->id, 'document_id' => $document->getKey(), 'role' => $role])->first();
    }

    /**
     * Small copies of the items' images as data: URIs, for printing (browser and PDF).
     * The copy is made once, next to the image, so long invoices stay light.
     *
     * @param  list<int>  $itemIds
     * @return array<int, string> item id => data: URI; items without an image are left out
     */
    public function itemImages(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $disk = Storage::disk(self::DISK);

        return Attachment::query()->where(['doc_type_id' => DocType::query()->where('name', 'item')->value('id'), 'role' => Attachment::ITEM_IMAGE])
            ->whereIn('document_id', array_unique($itemIds))->get()
            ->mapWithKeys(function (Attachment $image) use ($disk) {
                $thumb = self::thumbnailPath($image);
                if (! $disk->exists($thumb) && $disk->exists($image->path) && ($made = $this->thumbnail($disk->get($image->path))) !== null) {
                    $disk->put($thumb, $made);
                }

                return $disk->exists($thumb) ? [(int) $image->document_id => 'data:image/jpeg;base64,'.base64_encode($disk->get($thumb))] : [];
            })->all();
    }

    private function mark(Attachment $attachment, string $role, string $doctype, ?User $user, string $refusal): void
    {
        $extension = strtolower(pathinfo($attachment->file_name, PATHINFO_EXTENSION));
        if ($attachment->docType->name !== $doctype || ! in_array($extension, self::LOGO_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => $refusal]);
        }

        $document = Document::for(DocType::named($doctype))->newQuery()->findOrFail($attachment->document_id);
        $this->authorize($attachment->docType()->with('fields')->firstOrFail(), $document, $user, PermissionType::Write);

        DB::transaction(function () use ($attachment, $role) {
            Attachment::query()->where(['doc_type_id' => $attachment->doc_type_id, 'document_id' => $attachment->document_id, 'role' => $role])->update(['role' => null]);
            $attachment->update(['role' => $role]);
        });
    }

    private static function thumbnailPath(Attachment $attachment): string
    {
        return $attachment->path.'.thumb.jpg';
    }

    /** THUMBNAIL px square, the image centred on white (paper), as JPEG, so every print shows it the same size; null when the file isn't a readable image. */
    private function thumbnail(string $bytes): ?string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        [$w, $h] = [imagesx($source), imagesy($source)];
        $scale = min(1, self::THUMBNAIL / max($w, $h));
        [$tw, $th] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];

        $thumb = imagecreatetruecolor(self::THUMBNAIL, self::THUMBNAIL);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $source, intdiv(self::THUMBNAIL - $tw, 2), intdiv(self::THUMBNAIL - $th, 2), 0, 0, $tw, $th, $w, $h);
        ob_start();
        imagejpeg($thumb, null, 85);

        return (string) ob_get_clean();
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

    /** "120 MB of 1 GB used (11%)." */
    public function usage(): string
    {
        $used = $this->usedBytes();
        $limit = $this->limitBytes();

        return __(':used of :limit used (:percent%). Largest files first.', [
            'used' => self::human($used), 'limit' => self::human($limit), 'percent' => $limit ? (int) floor(100 * $used / $limit) : 0,
        ]);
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
