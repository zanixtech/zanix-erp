<?php

namespace App\Selling;

use App\Attachments\AttachmentService;
use App\Models\Attachment;
use App\Models\CustomerNote;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Tenancy\TenantAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Notes on a customer, with files (Aga, 2027-01-01): whoever may see the
 * customer reads them, whoever may change the customer writes them. A note is
 * edited and deleted by the person who wrote it, or an administrator.
 */
final class CustomerNotes
{
    public const MAX_LENGTH = 20000;

    public function __construct(private readonly AttachmentService $attachments, private readonly Permissions $permissions) {}

    /** @return array<string, mixed> for the customer's page */
    public function for(Document $customer, User $user): array
    {
        return [
            'canAdd' => $this->permissions->can($user, $customer->docType(), PermissionType::Write),
            'items' => CustomerNote::query()->with(['author', 'files'])->where('customer_id', $customer->getKey())
                ->orderByDesc('is_pinned')->orderByDesc('id')->get()
                ->map(fn (CustomerNote $note) => [
                    'id' => $note->id,
                    'body' => (string) $note->body,
                    'pinned' => $note->is_pinned,
                    'by' => $note->author?->name ?? __('Zanix'),
                    'when' => $note->created_at->diffForHumans(),
                    'at' => $note->created_at->format('Y-m-d H:i'),
                    'edited' => $note->edited_at?->format('Y-m-d H:i'),
                    'canChange' => $this->mayChange($note, $user),
                    'files' => $note->files->map(AttachmentService::listed(...))->all(),
                ])->all(),
        ];
    }

    /**
     * Saves a new note, or changes one.
     *
     * @param  list<UploadedFile>  $files
     * @param  list<int>  $remove  ids of its files to take off
     */
    public function save(Document $customer, ?CustomerNote $note, ?string $body, array $files, array $remove, User $user): CustomerNote
    {
        app(TenantAccess::class)->assertWritable();
        $this->permissions->authorize($user, $customer->docType(), PermissionType::Write);
        $note && abort_unless($this->mayChange($note, $user), 403, __('Only the person who wrote this note, or an administrator, can change it.'));
        $body = trim((string) $body);
        $kept = $note ? $note->files()->whereNotIn('id', $remove)->count() : 0;
        if ($body === '' && $files === [] && $kept === 0) {
            throw ValidationException::withMessages(['body' => __('Write something or add a file.')]);
        }

        return $this->attachments->together(function () use ($customer, $note, $body, $files, $remove, $user) {
            if (! $note) {
                $note = CustomerNote::query()->create(['customer_id' => $customer->getKey(), 'body' => $body ?: null, 'created_by' => $user->id]);
            } else {
                $note->update(['body' => $body ?: null, 'edited_at' => now()]);
                $note->files()->whereIn('id', $remove)->get()->each(fn (Attachment $file) => $this->attachments->delete($file, $user));
            }
            foreach ($files as $file) {
                $this->attachments->store($customer, $file, $user, link: ['customer_note_id' => $note->id]);
            }

            return $note;
        });
    }

    public function pin(Document $customer, CustomerNote $note, bool $on, User $user): void
    {
        app(TenantAccess::class)->assertWritable();
        $this->permissions->authorize($user, $customer->docType(), PermissionType::Write);
        $note->update(['is_pinned' => $on]);
    }

    public function delete(Document $customer, CustomerNote $note, User $user): void
    {
        app(TenantAccess::class)->assertWritable();
        $this->permissions->authorize($user, $customer->docType(), PermissionType::Write);
        abort_unless($this->mayChange($note, $user), 403, __('Only the person who wrote this note, or an administrator, can change it.'));

        DB::transaction(function () use ($note) {
            $this->attachments->discard($note->files()->get());
            $note->delete();
        });
    }

    /** A customer being deleted takes their notes, private details and the files of both along. */
    public function forget(int $customerId): void
    {
        $this->attachments->discard(Attachment::query()
            ->where(['doc_type_id' => DocType::query()->where('name', 'customer')->value('id'), 'document_id' => $customerId])
            ->where(fn ($q) => $q->whereNotNull('customer_note_id')->orWhereNotNull('private_detail_id'))->get());
        DB::table('customer_notes')->where('customer_id', $customerId)->delete();
        DB::table('customer_private_details')->where('customer_id', $customerId)->delete();
    }

    private function mayChange(CustomerNote $note, User $user): bool
    {
        return $user->is_admin || ((int) $note->created_by === $user->id && $this->permissions->can($user, DocType::named('customer'), PermissionType::Write));
    }
}
