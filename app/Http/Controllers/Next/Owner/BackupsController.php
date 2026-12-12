<?php

namespace App\Http\Controllers\Next\Owner;

use App\Billing\Backups;
use App\Enums\OwnerRole;
use App\Frontend\Area;
use App\Frontend\Paged;
use App\Models\TenantBackup;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Number;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Owner portal → Backups (spec §8.2–8.3): customers' full backups, e.g. the final one of a deleted customer, kept 90 days. The owner only. */
final class BackupsController
{
    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $this->allow();
        $search = trim($request->string('search')->toString());
        $base = Area::Owner->url('backups');

        $page = TenantBackup::query()
            ->when($search !== '', fn ($q) => $q->where('tenant_name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('Owner/Backups', [
            'search' => $search,
            'backups' => Paged::of($page, fn (TenantBackup $b) => [
                'id' => $b->id,
                'customer' => $b->tenant_name,
                'subdomain' => $b->subdomain,
                'why' => match ($b->reason) {
                    'deleted' => __('Final backup on delete'), 'update' => __('Before an update'), default => __((string) $b->reason),
                },
                'made' => $b->created_at?->format('Y-m-d H:i'),
                'by' => $b->made_by,
                'size' => Number::fileSize((int) $b->size),
                'removedOn' => $b->delete_after?->toDateString(),
                'downloadUrl' => "{$base}/{$b->id}/download",
            ]),
        ]);
    }

    /** The backup file itself; a plain link opens this, so a problem is told in the response, not in a screen. */
    public function download(int $id): StreamedResponse|HttpResponse
    {
        $this->allow();
        $backup = TenantBackup::query()->find($id);
        if (! $backup) {
            return $this->notFound(__('This backup no longer exists; backups are removed after :days days. Open the backup list again.', ['days' => Backups::KEEP_DAYS]));
        }
        if (! Backups::disk()->exists($backup->path)) {
            return $this->notFound(__('The backup file is no longer on the server (:file), so it can\'t be downloaded. Ask the person who runs the server whether a copy was kept elsewhere.',
                ['file' => basename($backup->path)]));
        }

        return Backups::disk()->download($backup->path, basename($backup->path));
    }

    /** Laravel's own 404 page leaves the reason out; this one says it. */
    private function notFound(string $message): HttpResponse
    {
        return response($message, 404)->header('Content-Type', 'text/plain; charset=utf-8');
    }

    private function allow(): void
    {
        abort_unless((bool) OwnerRole::current()?->isOwner(), 403, __('Only the owner can see customers\' backups. Ask the owner if you need one.'));
    }
}
