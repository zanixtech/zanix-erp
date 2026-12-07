<?php

namespace App\Metadata;

use App\Models\Company;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\FieldDefault;
use App\Models\User;
use App\Permissions\Permissions;

/**
 * Default values for new documents (spec §4.2). Precedence, highest first:
 * the user's own default, the user's roles, the company, the field's default.
 */
class FieldDefaults
{
    /** @return array<string, mixed> fieldname => value, for every field that has a default */
    public function for(DocType $docType, ?User $user, ?Company $company): array
    {
        $scoped = FieldDefault::query()
            ->where('doc_type_id', $docType->id)
            ->where(function ($q) use ($user, $company) {
                if ($user) {
                    $q->orWhere(fn ($q) => $q->where('scope', DefaultScope::User)->where('scope_id', $user->id));
                    if ($roles = $user->roleIds()) {
                        $q->orWhere(fn ($q) => $q->where('scope', DefaultScope::Role)->whereIn('scope_id', $roles));
                    }
                }
                if ($company) {
                    $q->orWhere(fn ($q) => $q->where('scope', DefaultScope::Company)->where('scope_id', $company->id));
                }
            })
            ->get()
            ->groupBy('fieldname');

        $values = [];

        foreach ($docType->dataFields() as $field) {
            $value = $field->default_value;

            $rows = $scoped->get($field->fieldname);
            foreach (array_reverse(DefaultScope::precedence()) as $scope) {
                $row = $rows?->first(fn (FieldDefault $d) => $d->scope === $scope);
                if ($row && $row->value !== null && $row->value !== '') {
                    $value = $row->value;
                }
            }

            if ($value !== null && $value !== '') {
                $values[$field->fieldname] = $this->resolve($field, $value);
            }
        }

        if ($docType->is_company_scoped && $company && ! isset($values['company_id'])) {
            $values['company_id'] = $company->id;
        }

        // A user restricted to exactly one branch (company, warehouse ...) gets it filled in.
        if ($user) {
            foreach ($docType->dataFields()->where('fieldtype', FieldType::Link) as $field) {
                $target = DocType::query()->where('name', $field->linkTarget())->first();
                $allowed = $target ? app(Permissions::class)->allowedIds($user, $target) : null;

                if ($allowed !== null && count($allowed) === 1 && ! in_array($values[$field->fieldname] ?? null, $allowed)) {
                    $values[$field->fieldname] = $allowed[0];
                }
            }
        }

        return $values;
    }

    public function set(DocType $docType, string $fieldname, DefaultScope $scope, int $scopeId, ?string $value): void
    {
        if ($value === null || $value === '') {
            FieldDefault::query()->where([
                'doc_type_id' => $docType->id, 'fieldname' => $fieldname, 'scope' => $scope, 'scope_id' => $scopeId,
            ])->delete();

            return;
        }

        FieldDefault::query()->updateOrCreate(
            ['doc_type_id' => $docType->id, 'fieldname' => $fieldname, 'scope' => $scope, 'scope_id' => $scopeId],
            ['value' => $value],
        );
    }

    /**
     * Saves the defaults a form sent for one scope: ticks as "1" or nothing, an
     * empty value removes the default. Read-only fields and $skip are left alone.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $skip
     */
    public function saveForm(DocType $docType, DefaultScope $scope, int $scopeId, array $values, array $skip = []): void
    {
        foreach ($docType->dataFields() as $field) {
            if (! array_key_exists($field->fieldname, $values) || $field->is_read_only || in_array($field->fieldname, $skip, true)) {
                continue;
            }
            $value = $values[$field->fieldname];
            $this->set($docType, $field->fieldname, $scope, $scopeId,
                is_bool($value) ? ($value ? '1' : null) : ($value === null || $value === '' ? null : (string) $value));
        }
    }

    /** @return array<string, string> fieldname => value set exactly at this scope */
    public function at(DocType $docType, DefaultScope $scope, int $scopeId): array
    {
        return FieldDefault::query()
            ->where(['doc_type_id' => $docType->id, 'scope' => $scope, 'scope_id' => $scopeId])
            ->pluck('value', 'fieldname')->all();
    }

    /** "Today" / "Now" work as dynamic defaults for dates, like ERPNext. */
    private function resolve(DocField $field, string $value): mixed
    {
        return match (true) {
            $field->fieldtype === FieldType::Date && strcasecmp($value, 'today') === 0 => now()->toDateString(),
            $field->fieldtype === FieldType::Datetime && strcasecmp($value, 'now') === 0 => now()->toDateTimeString(),
            $field->fieldtype === FieldType::Check => in_array(strtolower($value), ['1', 'true', 'yes'], true),
            default => $value,
        };
    }
}
