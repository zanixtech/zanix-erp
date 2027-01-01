<?php

namespace App\Selling;

use App\Attachments\AttachmentService;
use App\Models\Attachment;
use App\Models\CustomerPrivateDetail;
use App\Models\Document;
use App\Models\User;
use App\Permissions\SecurityLog;
use App\Tenancy\TenantAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Private details of a customer (Aga, 2027-01-01): emails and passwords, API
 * keys and the like, with files. For administrators and roles with "Sees
 * customers' private details" only; nobody else is told they exist. Usernames,
 * secrets, notes and files are encrypted at rest. The page never carries a
 * secret: it is fetched when asked for, and that goes to the security log.
 */
final class CustomerPrivateDetails
{
    public function __construct(private readonly AttachmentService $attachments, private readonly SecurityLog $log) {}

    public static function visibleTo(User $user): bool
    {
        return $user->is_admin || DB::table('roles')->join('role_user', 'role_user.role_id', '=', 'roles.id')
            ->where(['role_user.user_id' => $user->id, 'roles.can_see_private' => true])->exists();
    }

    /** @return array<string, mixed>|null for the customer's page; null for those who may not see them */
    public function for(Document $customer, User $user): ?array
    {
        if (! self::visibleTo($user)) {
            return null;
        }

        return [
            'items' => CustomerPrivateDetail::query()->with(['editor', 'files'])->where('customer_id', $customer->getKey())->orderBy('title')->orderBy('id')->get()
                ->map(fn (CustomerPrivateDetail $detail) => [
                    'id' => $detail->id,
                    'kind' => $detail->kind,
                    'title' => $detail->title,
                    'url' => $detail->url,
                    'username' => $detail->username,
                    'hasSecret' => filled($detail->secret),
                    'hasDetails' => filled($detail->details),
                    'by' => $detail->editor?->name ?? __('Zanix'),
                    'when' => $detail->updated_at->diffForHumans(),
                    'files' => $detail->files->map(AttachmentService::listed(...))->all(),
                ])->all(),
        ];
    }

    /**
     * Saves new private details, or changes them.
     *
     * @param  array<string, mixed>  $data  kind, title, url, username, secret (kept exactly as typed), details
     * @param  list<UploadedFile>  $files
     * @param  list<int>  $remove  ids of its files to take off
     */
    public function save(Document $customer, ?CustomerPrivateDetail $detail, array $data, array $files, array $remove, User $user): CustomerPrivateDetail
    {
        $this->authorize($user);
        app(TenantAccess::class)->assertWritable();
        $url = trim((string) ($data['url'] ?? ''));
        // "mail.example.com" is a web address too; only http and https ones are kept, as the page makes links of them.
        $data['url'] = $url === '' ? null : (preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) ? $url : 'https://'.$url);
        $data = Validator::make($data, [
            'kind' => ['required', Rule::in(CustomerPrivateDetail::KINDS)],
            'title' => ['required', 'string', 'max:140'],
            'url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'username' => ['nullable', 'string', 'max:500'],
            'secret' => ['nullable', 'string', 'max:10000'],
            'details' => ['nullable', 'string', 'max:10000'],
        ], ['url.url' => __('That isn\'t a web address. Type it like https://example.com.')],
            ['kind' => __('Type'), 'title' => __('Name'), 'url' => __('Web address'), 'username' => __('Email or username'), 'secret' => __('Password or key'), 'details' => __('Private notes')])->validate();

        return $this->attachments->together(function () use ($customer, $detail, $data, $files, $remove, $user) {
            $new = $detail === null;
            $detail ??= new CustomerPrivateDetail(['customer_id' => $customer->getKey(), 'created_by' => $user->id]);
            $detail->fill($data + ['url' => null, 'username' => null, 'secret' => null, 'details' => null])->fill(['updated_by' => $user->id])->save();
            if (! $new) {
                $detail->files()->whereIn('id', $remove)->get()->each(fn (Attachment $file) => $this->attachments->delete($file, $user));
            }
            foreach ($files as $file) {
                $this->attachments->store($customer, $file, $user, link: ['private_detail_id' => $detail->id]);
            }
            $this->record($new ? SecurityLog::PRIVATE_ADDED : SecurityLog::PRIVATE_CHANGED, $customer, $detail);

            return $detail;
        });
    }

    /** @return array{secret: string, details: string} what the page doesn't carry; written to the security log */
    public function reveal(Document $customer, CustomerPrivateDetail $detail, User $user): array
    {
        $this->authorize($user);
        $this->record(SecurityLog::PRIVATE_VIEWED, $customer, $detail);

        return ['secret' => (string) $detail->secret, 'details' => (string) $detail->details];
    }

    public function delete(Document $customer, CustomerPrivateDetail $detail, User $user): void
    {
        $this->authorize($user);
        app(TenantAccess::class)->assertWritable();
        DB::transaction(function () use ($customer, $detail) {
            $this->attachments->discard($detail->files()->get());
            $detail->delete();
            $this->record(SecurityLog::PRIVATE_DELETED, $customer, $detail);
        });
    }

    /** Someone without the right gets "not found", so they aren't told there is anything. */
    private function authorize(User $user): void
    {
        abort_unless(self::visibleTo($user), 404);
    }

    private function record(string $event, Document $customer, CustomerPrivateDetail $detail): void
    {
        $this->log->record($event, ['customer' => $customer->title(), 'title' => $detail->title]);
    }
}
