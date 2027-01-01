<?php

namespace App\Permissions;

use App\Models\DocType;
use App\Models\Role;
use App\Models\RolePermission;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Creates and changes roles; every change goes to the security log (spec §4.11). */
class RoleManager
{
    public function __construct(private readonly SecurityLog $log, private readonly Permissions $permissions) {}

    /**
     * Saves a role from the roles screen: name and description, selling controls and permissions, in one go.
     *
     * @param  array{name?: string, description?: ?string, max_discount?: mixed, can_approve?: bool, can_see_private?: bool, permissions?: array<int, list<string>>}  $data
     */
    public function save(?Role $role, array $data): Role
    {
        return DB::transaction(function () use ($role, $data) {
            $role = $role
                ? $this->update($role, (string) ($data['name'] ?? ''), $data['description'] ?? null)
                : $this->create((string) ($data['name'] ?? ''), $data['description'] ?? null);
            $this->setPermissions($role, $data['permissions'] ?? []);
            $this->setControls($role, $data['max_discount'] ?? null, (bool) ($data['can_approve'] ?? false));
            $this->setSeesPrivate($role, (bool) ($data['can_see_private'] ?? false));

            return $role;
        });
    }

    public function create(string $name, ?string $description = null): Role
    {
        $this->validateName($name, null);

        return DB::transaction(function () use ($name, $description) {
            $role = Role::query()->create(['name' => trim($name), 'description' => $description]);
            $this->log->record(SecurityLog::ROLE_CREATED, ['role' => $role->name]);

            return $role;
        });
    }

    public function update(Role $role, string $name, ?string $description): Role
    {
        $this->validateName($name, $role->id);

        return DB::transaction(function () use ($role, $name, $description) {
            $old = $role->name;
            $role->update(['name' => trim($name), 'description' => $description]);

            if ($old !== $role->name) {
                $this->log->record(SecurityLog::ROLE_RENAMED, ['from' => $old, 'to' => $role->name]);
            }

            return $role;
        });
    }

    /**
     * The role's selling controls (spec §6.3): the biggest discount without a
     * manager's approval (null = no limit), and whether its users approve.
     */
    public function setControls(Role $role, mixed $maxDiscount, bool $canApprove): void
    {
        $max = Decimal::is($maxDiscount) ? (string) $maxDiscount : null;
        if ($max !== null && (bccomp($max, '0', 9) < 0 || bccomp($max, '100', 9) > 0)) {
            throw ValidationException::withMessages(['max_discount' => __('The maximum discount is a percentage from 0 to 100, or empty for no limit.')]);
        }
        $before = [$role->max_discount === null ? null : (string) $role->max_discount, (bool) $role->can_approve];
        $role->forceFill(['max_discount' => $max, 'can_approve' => $canApprove])->save();
        if ($before !== [$max === null ? null : (string) $role->refresh()->max_discount, $canApprove]) {
            $this->log->record(SecurityLog::ROLE_PERMISSIONS_CHANGED, ['role' => $role->name, 'max_discount' => $max, 'can_approve' => $canApprove]);
        }
    }

    /** Whether the role's users see and manage customers' private details (App\Selling\CustomerPrivateDetails). */
    public function setSeesPrivate(Role $role, bool $on): void
    {
        if ((bool) $role->can_see_private !== $on) {
            $role->forceFill(['can_see_private' => $on])->save();
            $this->log->record(SecurityLog::ROLE_PERMISSIONS_CHANGED, ['role' => $role->name, 'can_see_private' => $on]);
        }
    }

    public function delete(Role $role): void
    {
        DB::transaction(function () use ($role) {
            $users = $role->users()->pluck('email')->all();
            $role->delete();
            $this->log->record(SecurityLog::ROLE_DELETED, ['role' => $role->name, 'users' => $users]);
            $this->permissions->forget();
        });
    }

    /**
     * Replaces the role's permissions. Only real changes are logged, as
     * "Company: + Create, − Delete".
     *
     * @param  array<int, list<string>>  $matrix  doc type id => permission values, e.g. [3 => ['read', 'create']]
     */
    public function setPermissions(Role $role, array $matrix): void
    {
        DB::transaction(function () use ($role, $matrix) {
            $current = $role->permissions()->get()->keyBy('doc_type_id');
            $changes = [];

            foreach (DocType::query()->where('is_child', false)->get() as $docType) {
                $wanted = array_intersect($matrix[$docType->id] ?? [], array_map(fn ($p) => $p->value, PermissionType::for($docType)));
                // Anything a role may do with a document starts with seeing it.
                if ($wanted !== []) {
                    $wanted[] = PermissionType::Read->value;
                }

                $row = $current->get($docType->id) ?? new RolePermission(['role_id' => $role->id, 'doc_type_id' => $docType->id]);
                $added = $removed = [];

                foreach (PermissionType::cases() as $permission) {
                    $on = in_array($permission->value, $wanted, true);
                    if ((bool) $row->{$permission->column()} !== $on) {
                        $on ? $added[] = $permission->label() : $removed[] = $permission->label();
                    }
                    $row->{$permission->column()} = $on;
                }

                if ($added || $removed) {
                    $changes[$docType->displayLabel()] = array_filter(['added' => $added, 'removed' => $removed]);
                    $row->save();
                }
            }

            if ($changes) {
                $this->log->record(SecurityLog::ROLE_PERMISSIONS_CHANGED, ['role' => $role->name, 'changes' => $changes]);
            }

            $this->permissions->forget();
        });
    }

    /** @return array<int, list<string>> doc type id => permission values the role has */
    public function matrix(Role $role): array
    {
        $matrix = [];

        foreach ($role->permissions()->get() as $row) {
            foreach (PermissionType::cases() as $permission) {
                if ($row->{$permission->column()}) {
                    $matrix[$row->doc_type_id][] = $permission->value;
                }
            }
        }

        return $matrix;
    }

    private function validateName(string $name, ?int $ignoreId): void
    {
        Validator::make(['name' => trim($name)], [
            'name' => ['required', 'max:100', Rule::unique('roles', 'name')->ignore($ignoreId)],
        ], [
            'name.unique' => __('A role named ":input" already exists. Choose another name.'),
        ], ['name' => __('Role name')])->validate();
    }
}
