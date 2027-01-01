<?php

namespace App\Metadata;

use App\Models\DocType;
use App\Models\User;
use App\Models\UserHiddenField;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Optional fields a user hides on a form for themselves (spec §4.2). */
class UserFormPreferences
{
    /** @return list<string> */
    public function hiddenFields(User $user, DocType $docType): array
    {
        return UserHiddenField::query()
            ->where(['user_id' => $user->id, 'doc_type_id' => $docType->id])
            ->pluck('fieldname')->all();
    }

    /** @param list<string> $fieldnames */
    public function setHiddenFields(User $user, DocType $docType, array $fieldnames): void
    {
        foreach ($fieldnames as $fieldname) {
            // "items.free_qty": a column of one of the form's tables.
            [$table, $column] = str_contains($fieldname, '.') ? explode('.', $fieldname, 2) : [null, $fieldname];
            $tableField = $table === null ? null : $docType->field($table);
            $owner = $table === null ? $docType : ($tableField?->fieldtype === FieldType::Table ? $docType->childDocType($tableField) : null);
            $field = $owner?->field($column);

            if (! $field || ! $field->fieldtype->hasColumn()) {
                throw ValidationException::withMessages([
                    'hidden' => __('There is no field ":field" on :doctype.', ['field' => $fieldname, 'doctype' => $docType->displayLabel()]),
                ]);
            }

            if (! $field->canBeHidden()) {
                throw ValidationException::withMessages([
                    'hidden' => __(':field is required, so it cannot be hidden.', ['field' => $field->displayLabel()]),
                ]);
            }
        }

        DB::transaction(function () use ($user, $docType, $fieldnames) {
            UserHiddenField::query()->where(['user_id' => $user->id, 'doc_type_id' => $docType->id])->delete();

            foreach (array_unique($fieldnames) as $fieldname) {
                UserHiddenField::query()->create(['user_id' => $user->id, 'doc_type_id' => $docType->id, 'fieldname' => $fieldname]);
            }
        });
    }
}
