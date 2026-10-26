<?php

namespace App\Permissions;

use App\Billing\PlanLimits;
use App\Models\DocType;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRestriction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Creates and changes tenant users; access changes go to the security log (spec §4.11). */
class UserManager
{
    public function __construct(private readonly SecurityLog $log, private readonly Permissions $permissions) {}

    /** @param array{name: string, email: string, password: string, locale?: string, default_company_id?: ?int, is_admin?: bool} $data */
    public function create(array $data): User
    {
        $data = $this->validate($data, null, passwordRequired: true);
        app(PlanLimits::class)->checkUsers();

        return DB::transaction(function () use ($data) {
            $user = User::query()->create($data + ['is_active' => true]);
            $this->log->record(SecurityLog::USER_CREATED, ['email' => $user->email, 'administrator' => $user->is_admin], $user);

            return $user;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $user, array $data): User
    {
        $data = $this->validate($data, $user, passwordRequired: false);
        $this->guardSelfLockout($user, $data);
        if (! $user->is_active && ! empty($data['is_active'])) {
            app(PlanLimits::class)->checkUsers(); // switching a user back on counts against the plan too
        }

        return DB::transaction(function () use ($user, $data) {
            $wasAdmin = $user->is_admin;
            $wasActive = $user->is_active;

            if (blank($data['password'] ?? null)) {
                unset($data['password']);
            }

            $user->fill($data)->save();

            if ($user->is_admin !== $wasAdmin) {
                $this->log->record(SecurityLog::USER_ADMIN_CHANGED, ['administrator' => $user->is_admin], $user);
            }
            if ($user->is_active !== $wasActive) {
                $this->log->record(SecurityLog::USER_ACTIVE_CHANGED, ['active' => $user->is_active], $user);
            }
            if (isset($data['password'])) {
                $this->log->record(SecurityLog::USER_PASSWORD_SET, [], $user);
            }

            $this->permissions->forget();

            return $user;
        });
    }

    /** @param list<int> $roleIds */
    public function setRoles(User $user, array $roleIds): void
    {
        DB::transaction(function () use ($user, $roleIds) {
            $before = $user->roles()->pluck('name')->all();
            $user->roles()->sync(Role::query()->whereIn('id', $roleIds)->pluck('id'));
            $after = $user->roles()->pluck('name')->all();

            if ($added = array_values(array_diff($after, $before))) {
                $changes['added'] = $added;
            }
            if ($removed = array_values(array_diff($before, $after))) {
                $changes['removed'] = $removed;
            }
            if (isset($changes)) {
                $this->log->record(SecurityLog::USER_ROLES_CHANGED, $changes, $user);
            }

            $this->permissions->forget();
        });
    }

    /**
     * Sets which records of one doc type the user may use; an empty list removes the restriction.
     *
     * @param  list<int>  $valueIds
     */
    public function setRestrictions(User $user, DocType $docType, array $valueIds): void
    {
        DB::transaction(function () use ($user, $docType, $valueIds) {
            $before = UserRestriction::query()->where(['user_id' => $user->id, 'doc_type_id' => $docType->id])->pluck('value_id')->map(fn ($v) => (int) $v)->all();
            $after = array_values(array_unique(array_map('intval', $valueIds)));

            if (array_diff($before, $after) === [] && array_diff($after, $before) === []) {
                return;
            }

            UserRestriction::query()->where(['user_id' => $user->id, 'doc_type_id' => $docType->id])->delete();
            foreach ($after as $id) {
                UserRestriction::query()->create(['user_id' => $user->id, 'doc_type_id' => $docType->id, 'value_id' => $id]);
            }

            $titles = fn (array $ids) => $docType->newDocumentQuery()->whereKey($ids)->get()->map->title()->values()->all();
            $this->log->record(SecurityLog::USER_RESTRICTIONS_CHANGED, [
                'doctype' => $docType->displayLabel(),
                'before' => $titles($before),
                'after' => $titles($after),
            ], $user);

            $this->permissions->forget();
        });
    }

    /** @return array<string, mixed> */
    private function validate(array $data, ?User $user, bool $passwordRequired): array
    {
        $data['email'] = isset($data['email']) ? strtolower(trim($data['email'])) : ($user?->email);

        return Validator::make($data, [
            'name' => ['required', 'max:140'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user?->id)],
            'password' => [$passwordRequired ? 'required' : 'nullable', Password::min(10)],
            'locale' => ['sometimes', 'string', 'max:10'],
            'default_company_id' => ['sometimes', 'nullable', Rule::exists('companies', 'id')],
            'is_admin' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'email.unique' => __('A user with the email ":input" already exists. Each person signs in with their own email.'),
            'password.min' => __('The password must be at least 10 characters. Use a phrase that is easy to remember and hard to guess.'),
        ], ['name' => __('Full name'), 'email' => __('Email'), 'password' => __('Password')])->validate();
    }

    /** An administrator can't remove their own access, and the last administrator always stays. */
    private function guardSelfLockout(User $user, array $data): void
    {
        $removingAdmin = $user->is_admin && array_key_exists('is_admin', $data) && ! $data['is_admin'];
        $disabling = $user->is_active && array_key_exists('is_active', $data) && ! $data['is_active'];

        if (($removingAdmin || $disabling) && $user->id === auth()->id()) {
            throw ValidationException::withMessages([$removingAdmin ? 'is_admin' : 'is_active' => __('You can\'t remove your own access. Ask another administrator to do it.')]);
        }

        if (($removingAdmin || ($disabling && $user->is_admin))
            && ! User::query()->where('is_admin', true)->where('is_active', true)->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages([$removingAdmin ? 'is_admin' : 'is_active' => __(':name is the only active administrator. Make someone else an administrator first.', ['name' => $user->name])]);
        }
    }
}
