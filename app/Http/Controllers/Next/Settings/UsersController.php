<?php

namespace App\Http\Controllers\Next\Settings;

use App\Frontend\ReactUrl;
use App\Metadata\LinkOptions;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Role;
use App\Models\User;
use App\Notices\Notice;
use App\Permissions\Permissions;
use App\Permissions\UserAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Users of this company system, their roles and restrictions (spec §4.11). Administrators only. */
final class UsersController
{
    public function index(): Response
    {
        return Inertia::render('Settings/Users/Index', [
            'users' => User::query()->with('roles')->orderBy('name')->get()->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->roles->pluck('name')->all(),
                'admin' => (bool) $user->is_admin,
                'active' => (bool) $user->is_active,
                'url' => ReactUrl::to("settings/users/{$user->id}/edit", absolute: false),
            ])->all(),
            'createUrl' => ReactUrl::to('settings/users/create', absolute: false),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(string $subdomain, int $id): Response
    {
        return $this->form(User::query()->findOrFail($id));
    }

    public function store(Request $request, UserAccounts $accounts): RedirectResponse
    {
        $user = $accounts->save(null, $this->input($request));
        Notice::success(__(':name can now sign in.', ['name' => $user->name]))->send();

        return redirect(ReactUrl::to("settings/users/{$user->id}/edit", absolute: false));
    }

    public function update(Request $request, UserAccounts $accounts, string $subdomain, int $id): RedirectResponse
    {
        $accounts->save(User::query()->findOrFail($id), $this->input($request));
        Notice::success(__('Saved.'))->send();

        return back();
    }

    /** Records to limit a user to (companies, branches, warehouses, petty cash boxes). */
    public function options(Request $request, string $subdomain, string $doctype): JsonResponse
    {
        abort_unless(in_array($doctype, Permissions::RESTRICTABLE, true), 404);
        $options = app(LinkOptions::class)->search($doctype, $request->string('search')->toString() ?: null);

        return response()->json(collect($options)->map(fn ($label, $id) => ['value' => (string) $id, 'label' => $label])->values());
    }

    private function form(?User $user): Response
    {
        $restrictions = $user ? UserAccounts::restrictions($user) : [];

        return Inertia::render('Settings/Users/Form', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'locale' => $user->locale ?: 'en',
                'default_company_id' => $user->default_company_id ? (string) $user->default_company_id : '',
                'is_active' => (bool) $user->is_active,
                'is_admin' => (bool) $user->is_admin,
                'roles' => $user->roles()->pluck('roles.id')->map(fn ($id) => (string) $id)->all(),
            ] : null,
            'languages' => collect(UserAccounts::languages())->map(fn ($name, $code) => ['value' => $code, 'label' => $name])->values()->all(),
            'companies' => Company::query()->orderBy('name')->get()->map(fn (Company $c) => ['value' => (string) $c->id, 'label' => $c->name])->all(),
            'roles' => Role::query()->orderBy('name')->get()->map(fn (Role $r) => ['value' => (string) $r->id, 'label' => $r->name])->all(),
            'restrictable' => DocType::query()->whereIn('name', Permissions::RESTRICTABLE)->get()->map(fn (DocType $docType) => [
                'name' => $docType->name,
                'label' => __('Only these :doctype records', ['doctype' => $docType->displayLabel()]),
                'chosen' => collect($restrictions[$docType->name] ?? [])->map(fn ($id) => ['value' => (string) $id, 'label' => app(LinkOptions::class)->label($docType->name, $id) ?? "#{$id}"])->all(),
                'searchUrl' => ReactUrl::to("settings/users/options/{$docType->name}", absolute: false),
            ])->values()->all(),
            'saveUrl' => ReactUrl::to($user ? "settings/users/{$user->id}" : 'settings/users', absolute: false),
            'listUrl' => ReactUrl::to('settings/users', absolute: false),
        ]);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string'], 'email' => ['nullable', 'string'], 'password' => ['nullable', 'string'],
            'locale' => ['nullable', 'string'], 'default_company_id' => ['nullable', 'integer'],
            'is_admin' => ['boolean'], 'is_active' => ['boolean'],
            'roles' => ['array'], 'roles.*' => ['integer'],
            'restrictions' => ['array'], 'restrictions.*' => ['array'], 'restrictions.*.*' => ['integer'],
        ]);

        return $data + ['roles' => [], 'restrictions' => []];
    }
}
