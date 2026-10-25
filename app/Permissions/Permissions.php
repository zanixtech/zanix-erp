<?php

namespace App\Permissions;

use App\Billing\PlanLimits;
use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRestriction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Who may do what (spec §4.11).
 *
 *  - Administrators may do everything.
 *  - Other users get the union of their roles' permissions per doc type.
 *    Child doc types follow their parent document.
 *  - Restrictions limit which records a user sees: a user restricted to
 *    branches Erbil and Duhok only sees documents whose branch link is one
 *    of those (or empty), and can only choose those.
 */
class Permissions
{
    /** Doc types a user can be restricted to (when they exist in the tenant). */
    public const RESTRICTABLE = ['company', 'branch', 'warehouse', 'petty_cash_box'];

    /** @var array<string, array<int, array<string, bool>>> per user: doc type id => permission => allowed */
    private array $cache = [];

    public function can(User $user, DocType $docType, PermissionType $permission): bool
    {
        // A module outside the customer's plan doesn't exist for anyone, administrators included (spec §8.1).
        if (! app(PlanLimits::class)->allowsModule($docType->module)) {
            return false;
        }
        if ($user->is_admin) {
            return true;
        }

        return $this->matrix($user)[$docType->id][$permission->column()] ?? false;
    }

    /** @throws PermissionDenied */
    public function authorize(User $user, DocType $docType, PermissionType $permission): void
    {
        if (! $this->can($user, $docType, $permission)) {
            throw new PermissionDenied(__('You don\'t have permission to :action :doctype. Ask an administrator to give one of your roles the ":permission" permission for :doctype.', [
                'action' => strtolower($permission->label()),
                'doctype' => $docType->displayLabel(),
                'permission' => $permission->label(),
            ]));
        }
    }

    /**
     * Ids of the given doc type's records the user may use, or null when unrestricted.
     *
     * @return list<int>|null
     */
    public function allowedIds(User $user, DocType $restricted): ?array
    {
        if ($user->is_admin) {
            return null;
        }

        $ids = UserRestriction::query()
            ->where(['user_id' => $user->id, 'doc_type_id' => $restricted->id])
            ->pluck('value_id')->map(fn ($id) => (int) $id)->all();

        return $ids === [] ? null : $ids;
    }

    /** Limits a query on any doc type to the records the user may see. */
    public function scope(Builder $query, DocType $docType, User $user): Builder
    {
        $table = $docType->table_name;

        // The restricted doc type itself (e.g. the Branch list).
        if (($ids = $this->allowedIds($user, $docType)) !== null) {
            $query->whereIn("{$table}.id", $ids);
        }

        // Documents linking to a restricted doc type (e.g. invoices with a branch).
        foreach ($this->restrictedLinks($docType, $user) as [$field, $ids]) {
            $query->where(fn ($q) => $q->whereIn("{$table}.{$field->fieldname}", $ids)->orWhereNull("{$table}.{$field->fieldname}"));
        }

        return $query;
    }

    /**
     * Refuses values the user may not use, at the field (spec §4.10).
     *
     * @param  array<string, mixed>  $data
     */
    public function checkValues(DocType $docType, array $data, User $user): void
    {
        $errors = [];

        foreach ($this->restrictedLinks($docType, $user) as [$field, $ids, $target]) {
            $value = $data[$field->fieldname] ?? null;
            if (filled($value) && ! in_array((int) $value, $ids, true)) {
                $errors[$field->fieldname] = __('You can only use the :target records you have access to for :field. Choose one from the list, or ask an administrator for access.', [
                    'target' => $target->displayLabel(),
                    'field' => $field->displayLabel(),
                ]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** A record the user may not see is reported as missing, not forbidden, so ids can't be probed. */
    public function canSee(User $user, DocType $docType, int $id): bool
    {
        return $this->scope($docType->newDocumentQuery()->whereKey($id), $docType, $user)->exists();
    }

    /** @return list<array{0: DocField, 1: list<int>, 2: DocType}> link fields of this doc type that point at a restricted doc type */
    private function restrictedLinks(DocType $docType, User $user): array
    {
        if ($user->is_admin) {
            return [];
        }

        $links = [];

        foreach ($docType->dataFields() as $field) {
            if ($field->fieldtype !== FieldType::Link) {
                continue;
            }

            $target = DocType::query()->where('name', $field->linkTarget())->first();
            if ($target && ($ids = $this->allowedIds($user, $target)) !== null) {
                $links[] = [$field, $ids, $target];
            }
        }

        return $links;
    }

    /** @return array<int, array<string, bool>> */
    private function matrix(User $user): array
    {
        return $this->cache[$user->id] ??= $this->build($user);
    }

    /** @return array<int, array<string, bool>> */
    private function build(User $user): array
    {
        $rows = RolePermission::query()
            ->whereIn('role_id', $user->roleIds())
            ->get();

        $matrix = [];
        foreach ($rows as $row) {
            foreach (PermissionType::cases() as $permission) {
                $column = $permission->column();
                $matrix[$row->doc_type_id][$column] = ($matrix[$row->doc_type_id][$column] ?? false) || $row->{$column};
            }
        }

        // Child doc types (document lines) follow their parent document.
        foreach (DocType::query()->where('is_child', false)->with('fields')->get() as $parent) {
            foreach ($parent->tableFields() as $table) {
                $childId = DocType::query()->where('name', $table->options)->value('id');
                if ($childId && isset($matrix[$parent->id])) {
                    $matrix[$childId] = $matrix[$parent->id];
                }
            }
        }

        return $matrix;
    }

    public function forget(): void
    {
        $this->cache = [];
    }
}
