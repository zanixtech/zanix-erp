<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Frontend\Paged;
use App\Frontend\ReactUrl;
use App\Models\Release;
use App\Models\Tenant;
use App\Notices\Notice;
use App\Owner\Releases;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner portal → Releases (spec §4.8, §8.5): each deploy appears unpublished;
 * the owner edits the notes, marks it mandatory (with a deadline) or optional,
 * and publishes it. For the owner only.
 */
final class ReleasesController
{
    private const PER_PAGE = 25;

    public function __construct(private readonly Releases $releases) {}

    public function index(Request $request): Response
    {
        $this->allow();
        $search = trim($request->string('search')->toString());

        $page = Release::query()
            ->when($search !== '', fn ($q) => $q->where('version', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();
        $customers = Tenant::query()->whereIn('app_version', collect($page->items())->pluck('version'))
            ->groupBy('app_version')->selectRaw('app_version, count(*) as n')->pluck('n', 'app_version');

        return Inertia::render('Owner/Releases', [
            'releases' => Paged::of($page, fn (Release $r) => [
                'id' => $r->id,
                'version' => $r->version,
                'githubUrl' => $r->github_url ?: null,
                'deployed' => $r->created_at?->format('Y-m-d H:i'),
                'published' => $r->published_at?->format('Y-m-d H:i'),
                'publishedBy' => $r->published_by ?: null,
                'mandatory' => (bool) $r->is_mandatory,
                'deadline' => $r->deadline_at?->format('Y-m-d H:i'),
                'customers' => (int) ($customers[$r->version] ?? 0),
                'onServer' => $this->releases->onServer($r),
                'publishQuestion' => $this->releases->publishQuestion($r),
                'editUrl' => $this->url("{$r->id}/edit"),
                'publishUrl' => $this->url("{$r->id}/publish"),
                'unpublishUrl' => $this->url("{$r->id}/unpublish"),
            ]),
            'search' => $search,
        ]);
    }

    public function edit(int $id): Response
    {
        $this->allow();
        $release = Release::query()->findOrFail($id);

        return Inertia::render('Owner/ReleaseForm', [
            'release' => [
                'id' => $release->id,
                'version' => $release->version,
                'notes' => (string) $release->notes,
                'is_mandatory' => (bool) $release->is_mandatory,
                'deadline_at' => $release->deadline_at?->format('Y-m-d\TH:i') ?? '',
                'published' => $release->published_at?->format('Y-m-d H:i'),
            ],
            'notesHtml' => $this->releases->notesHtml($release),
            'saveUrl' => $this->url((string) $release->id),
            'listUrl' => $this->url(),
        ]);
    }

    /** Saved, then back on the page so the owner sees the notes as customers will. */
    public function update(Request $request, int $id): RedirectResponse
    {
        $this->allow();
        $this->releases->save(Release::query()->findOrFail($id), $request->only(['notes', 'is_mandatory', 'deadline_at']));
        Notice::success(__('Saved.'))->send();

        return redirect($this->url("{$id}/edit"));
    }

    public function publish(Request $request, int $id): RedirectResponse
    {
        $this->allow();
        $release = Release::query()->findOrFail($id);
        try {
            $this->releases->publish($release, $request->user('owner')?->name);
        } catch (ValidationException $e) {
            Notice::danger((string) collect($e->errors())->flatten()->first())->persistent()->send();

            return back();
        }
        Notice::success($this->releases->publishedMessage($release))->send();

        return back();
    }

    public function unpublish(int $id): RedirectResponse
    {
        $this->allow();
        $release = Release::query()->findOrFail($id);
        $this->releases->unpublish($release);
        Notice::success(__(':version is no longer offered to customers.', ['version' => $release->version]))->send();

        return back();
    }

    private function allow(): void
    {
        abort_unless((bool) OwnerRole::current()?->isOwner(), 403, __('Only the owner can edit and publish releases. Ask the owner if a release needs to go out.'));
    }

    private function url(string $rest = ''): string
    {
        return ReactUrl::to(rtrim(config('zanix.owner_path').'/releases/'.$rest, '/'), absolute: false);
    }
}
