<?php

namespace App\Owner;

use App\Enums\OwnerRole;
use App\Models\OwnerUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The owner portal's own users and their roles (spec §8.7), saved from the
 * React screen and the Filament pages until Filament is removed. The portal
 * always keeps one active owner, so someone can still manage it.
 */
final class Staff
{
    /** @return array<string, string> role => what it may do */
    public static function roles(): array
    {
        return [
            OwnerRole::Owner->value => __('Owner: everything'),
            OwnerRole::Support->value => __('Support: customers and translations, no money'),
            OwnerRole::Finance->value => __('Finance: plans, payments and revenue'),
        ];
    }

    /**
     * Creates the staff member, or changes them; an empty password leaves it as it is.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function save(?OwnerUser $user, array $data): OwnerUser
    {
        if (array_key_exists('password', $data) && blank($data['password'])) {
            unset($data['password']);
        }
        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        $values = Validator::make($data, [
            'name' => ['required', 'string', 'max:140'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(OwnerUser::class, 'email')->ignore($user?->id)],
            'password' => [$user ? 'sometimes' : 'required', 'string', 'min:12'],
            'role' => ['required', Rule::enum(OwnerRole::class)],
            'is_active' => ['boolean'],
        ], [
            'email.unique' => __(':email is already a staff member. Use another email, or edit that staff member.', ['email' => (string) ($data['email'] ?? '')]),
            'password.min' => __('The password needs at least 12 characters. Choose a longer one.'),
        ], [
            'name' => __('Name'),
            'email' => __('Email'),
            'password' => __('Password'),
            'role' => __('Role'),
            'is_active' => __('Can sign in'),
        ])->validate();

        $values['is_active'] = (bool) ($values['is_active'] ?? $user?->is_active ?? true);

        return DB::connection((new OwnerUser)->getConnectionName())->transaction(function () use ($user, $values) {
            if ($user) {
                $this->keepAnOwner($user, $values);
            }
            $user ??= new OwnerUser;
            $user->fill($values)->save();

            return $user;
        });
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    private function keepAnOwner(OwnerUser $user, array $values): void
    {
        $staysOwner = $values['role'] === OwnerRole::Owner->value && $values['is_active'];
        if ($user->role !== OwnerRole::Owner || $staysOwner) {
            return;
        }
        $otherOwners = OwnerUser::query()->where('role', OwnerRole::Owner->value)->where('is_active', true)
            ->whereKeyNot($user->getKey())->lockForUpdate()->exists();
        if (! $otherOwners) {
            throw ValidationException::withMessages(['role' => __(':name is the only active owner. Make someone else an owner first.', ['name' => $user->name])]);
        }
    }
}
