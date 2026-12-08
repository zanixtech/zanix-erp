<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Frontend\ReactUrl;
use App\Models\OwnerUser;
use App\Notices\Notice;
use App\Owner\Staff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Owner portal → Staff (spec §8.7): the portal's own users and their roles. For the owner only. */
final class StaffController
{
    public function index(Request $request): Response
    {
        $this->allow();
        $search = trim($request->string('search')->toString());
        $like = '%'.addcslashes($search, '%_\\').'%';

        return Inertia::render('Owner/Staff', [
            'staff' => OwnerUser::query()
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like)))
                ->orderBy('name')->orderBy('id')->get()
                ->map(fn (OwnerUser $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->role?->label(),
                    'active' => (bool) $u->is_active,
                    'editUrl' => $this->url("{$u->id}/edit"),
                ])->all(),
            'search' => $search,
            'createUrl' => $this->url('create'),
        ]);
    }

    public function create(): Response
    {
        $this->allow();

        return $this->form(null);
    }

    public function edit(int $id): Response
    {
        $this->allow();

        return $this->form(OwnerUser::query()->findOrFail($id));
    }

    public function store(Request $request, Staff $staff): RedirectResponse
    {
        $this->allow();
        $staff->save(null, $this->input($request));
        Notice::success(__('Saved.'))->send();

        return redirect($this->url());
    }

    public function update(Request $request, Staff $staff, int $id): RedirectResponse
    {
        $this->allow();
        $staff->save(OwnerUser::query()->findOrFail($id), $this->input($request));
        Notice::success(__('Saved.'))->send();

        return redirect($this->url());
    }

    private function form(?OwnerUser $user): Response
    {
        return Inertia::render('Owner/StaffForm', [
            'member' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role?->value ?? OwnerRole::Support->value,
                'is_active' => (bool) $user->is_active,
            ] : null,
            'roles' => collect(Staff::roles())->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'saveUrl' => $this->url($user ? (string) $user->id : ''),
            'listUrl' => $this->url(),
        ]);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->only(['name', 'email', 'password', 'role', 'is_active']);
    }

    private function allow(): void
    {
        abort_unless((bool) OwnerRole::current()?->isOwner(), 403, __('Only the owner can manage the portal\'s staff. Ask the owner if someone needs access or a different role.'));
    }

    private function url(string $rest = ''): string
    {
        return ReactUrl::to(rtrim(config('zanix.owner_path').'/staff/'.$rest, '/'), absolute: false);
    }
}
