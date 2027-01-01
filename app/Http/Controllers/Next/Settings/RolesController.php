<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\ReactUrl;
use App\Models\DocType;
use App\Models\Role;
use App\Notices\Notice;
use App\Permissions\PermissionType;
use App\Permissions\RoleManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Roles and what they may do with each document type (spec §4.11). Administrators only. */
final class RolesController
{
    public function index(): Response
    {
        return Inertia::render('Settings/Roles/Index', [
            'roles' => Role::query()->withCount('users')->orderBy('name')->get()->map(fn (Role $role) => [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description,
                'users' => $role->users_count,
                'url' => ReactUrl::to("settings/roles/{$role->id}/edit", absolute: false),
                'deleteUrl' => ReactUrl::to("settings/roles/{$role->id}", absolute: false),
                'deleteDetail' => trans_choice('{0} No users have this role.|{1} 1 user loses the permissions of this role.|[2,*] :count users lose the permissions of this role.', $role->users_count, ['count' => $role->users_count]),
            ])->all(),
            'createUrl' => ReactUrl::to('settings/roles/create', absolute: false),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(string $subdomain, int $id): Response
    {
        return $this->form(Role::query()->findOrFail($id));
    }

    public function store(Request $request, RoleManager $roles): RedirectResponse
    {
        $role = $roles->save(null, $this->input($request));
        Notice::success(__('Saved.'))->send();

        return redirect(ReactUrl::to("settings/roles/{$role->id}/edit", absolute: false));
    }

    public function update(Request $request, RoleManager $roles, string $subdomain, int $id): RedirectResponse
    {
        $roles->save(Role::query()->findOrFail($id), $this->input($request));
        Notice::success(__('Saved.'))->send();

        return back();
    }

    public function destroy(RoleManager $roles, string $subdomain, int $id): RedirectResponse
    {
        $role = Role::query()->findOrFail($id);
        $roles->delete($role);
        Notice::success(__(':role deleted.', ['role' => $role->name]))->send();

        return redirect(ReactUrl::to('settings/roles', absolute: false));
    }

    private function form(?Role $role): Response
    {
        return Inertia::render('Settings/Roles/Form', [
            'role' => $role ? [
                'id' => $role->id,
                'name' => $role->name,
                'description' => $role->description ?? '',
                'max_discount' => $role->max_discount === null ? '' : self::plain((string) $role->max_discount),
                'can_approve' => (bool) $role->can_approve,
                'can_see_private' => (bool) $role->can_see_private,
                'permissions' => (object) app(RoleManager::class)->matrix($role),
            ] : null,
            // One group per module; one row of permissions per document type.
            'modules' => DocType::query()->where('is_child', false)->orderBy('module')->orderBy('id')->get()->groupBy('module')
                ->map(fn ($docTypes, $module) => [
                    'label' => (string) str($module)->headline(),
                    'docTypes' => $docTypes->map(fn (DocType $docType) => [
                        'id' => $docType->id,
                        'label' => $docType->displayLabel(),
                        'permissions' => collect(PermissionType::for($docType))->map(fn (PermissionType $p) => ['value' => $p->value, 'label' => $p->label()])->all(),
                    ])->values()->all(),
                ])->values()->all(),
            'saveUrl' => ReactUrl::to($role ? "settings/roles/{$role->id}" : 'settings/roles', absolute: false),
            'listUrl' => ReactUrl::to('settings/roles', absolute: false),
        ]);
    }

    /** "10.500000000" as "10.5"; "100" stays "100". */
    private static function plain(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string'], 'description' => ['nullable', 'string'],
            'max_discount' => ['nullable'], 'can_approve' => ['boolean'], 'can_see_private' => ['boolean'],
            'permissions' => ['array'], 'permissions.*' => ['array'], 'permissions.*.*' => ['string'],
        ]);

        return ['name' => (string) ($data['name'] ?? ''), 'description' => $data['description'] ?? null, 'max_discount' => ($data['max_discount'] ?? '') === '' ? null : $data['max_discount'],
            'can_approve' => (bool) ($data['can_approve'] ?? false), 'can_see_private' => (bool) ($data['can_see_private'] ?? false), 'permissions' => collect($data['permissions'] ?? [])->mapWithKeys(fn ($v, $k) => [(int) $k => array_values($v)])->all()];
    }
}
