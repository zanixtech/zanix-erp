<?php

namespace App\Metadata;

use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\ErpNext\Links;
use App\Models\Company;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Support\Digits;
use App\Tenancy\TenantAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates, changes and moves documents of any doc type through their
 * lifecycle, from metadata: input cleaning, defaults, child rows, validation
 * with field-level messages (spec §4.10), numbering, and the controller's
 * business rules. Used by the screens, imports and the API.
 *
 * Lifecycle (spec §4.12): a draft can be edited or deleted; a submitted
 * document can't be edited or deleted, only cancelled; a cancelled one can
 * be amended into a new draft. Cancelled documents are never deleted.
 */
class DocumentService
{
    public function __construct(
        private readonly NamingSeriesGenerator $naming,
        private readonly FieldDefaults $defaults,
        private readonly Permissions $permissions,
        private readonly AuditTrail $audit,
        private readonly DataTranslations $translations,
    ) {}

    /**
     * $user is the person acting: their permissions, restrictions and
     * defaults apply. Pass null only for system work (provisioning, imports
     * run by Zanix itself).
     *
     * @param  array<string, mixed>  $input  parent fields, plus a list of rows under each table field
     */
    public function create(DocType $docType, array $input, ?User $user = null, ?string $namingPattern = null): Document
    {
        app(TenantAccess::class)->assertWritable();
        if ($user) {
            $this->permissions->authorize($user, $docType, PermissionType::Create);
        }

        $company = $this->companyFor($docType, $input, $user);
        $translations = is_array($input['_translations'] ?? null) ? Digits::normalize($input['_translations']) : [];
        $data = array_merge($this->defaults->for($docType, $user, $company), $this->writable($docType, $input));
        $data = $this->validate($docType, $docType->controllerInstance()->prepare($data), null);
        $docType->controllerInstance()->validate($data, null);
        $this->checkAccess($docType, $data, $user, null);

        return $this->transaction(function () use ($docType, $data, $company, $namingPattern, $user, $translations) {
            if ($docType->naming_rule === NamingRule::ManualOrSeries && blank($data['name'] ?? null)
                && ! $this->naming->seriesFor($docType, $company, $namingPattern)) {
                throw ValidationException::withMessages([
                    'name' => __(':doctype needs an ID. Type one, or ask an administrator to set up a naming series so IDs are numbered automatically.', [
                        'doctype' => $docType->displayLabel(),
                    ]),
                ]);
            }

            if ($docType->hasNameColumn() && $this->needsGeneratedName($docType, $data)) {
                $date = $docType->date_field && filled($data[$docType->date_field] ?? null)
                    ? Carbon::parse($data[$docType->date_field]) : null;
                $data['name'] = $this->naming->next($docType, $company, $date, $namingPattern);
                // An ID can also be typed (e.g. CUST-0003): a number already taken that way is skipped.
                for ($tries = 0; $docType->naming_rule === NamingRule::ManualOrSeries && $tries < 1000
                    && DB::table($docType->table_name)->where('name', $data['name'])->exists(); $tries++) {
                    $data['name'] = $this->naming->next($docType, $company, $date, $namingPattern);
                }
            }

            if ($docType->is_submittable) {
                $data['docstatus'] = DocStatus::Draft;
            }

            $document = Document::for($docType);
            $document->fill($this->emptyToDefault($docType->table_name, $this->parentOnly($docType, $data)))->save();
            $this->saveRows($document, $data);
            $this->translations->save($docType, $document->getKey(), $translations);
            $docType->controllerInstance()->afterSave($document, true);
            $docType->controllerInstance()->afterCreate($document, $user);
            $this->audit->record($document, Activity::Created, $user);

            return $document->refresh();
        });
    }

    /**
     * What saving would work out (line amounts, totals …), without saving: the
     * form shows it as the user types. Nothing is kept, even if a step writes.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(DocType $docType, array $input, ?User $user = null): array
    {
        $company = $this->companyFor($docType, $input, $user);
        $data = array_merge($this->defaults->for($docType, $user, $company), $this->writable($docType, $input));

        DB::beginTransaction();
        try {
            return $docType->controllerInstance()->prepare($data);
        } finally {
            DB::rollBack();
        }
    }

    /** @param array<string, mixed> $input */
    public function update(Document $document, array $input, ?User $user = null): Document
    {
        app(TenantAccess::class)->assertWritable();
        $docType = $document->docType();
        $this->ensureDraft($document, 'change');

        if ($user) {
            $this->permissions->authorize($user, $docType, PermissionType::Write);
        }

        $changes = $this->writable($docType, $input);
        $translations = is_array($input['_translations'] ?? null) ? Digits::normalize($input['_translations']) : [];

        // The document number of a series doc type never changes after creation.
        if ($docType->naming_rule === NamingRule::Series) {
            unset($changes['name']);
        }

        $current = array_merge($document->attributesToArray(), $docType->controllerInstance()->liveValues($document));
        foreach ($docType->tableFields() as $table) {
            $current[$table->fieldname] = $this->rows($document, $table->fieldname)->map->attributesToArray()->all();
        }
        // An existing row keeps what the change doesn't mention (e.g. hidden links to the order line).
        foreach ($docType->tableFields() as $table) {
            if (isset($changes[$table->fieldname])) {
                $stored = collect($current[$table->fieldname])->keyBy('id');
                $changes[$table->fieldname] = array_map(fn (array $row) => isset($row['id']) && $stored->has($row['id'])
                    ? array_merge(Arr::only($stored[$row['id']], $docType->childDocType($table)->dataFields()->pluck('fieldname')->all()), $row)
                    : $row, $changes[$table->fieldname]);
            }
        }

        $data = $docType->controllerInstance()->prepare(array_merge($current, $changes));
        $data = $this->validate($docType, $data, $document->getKey());
        $docType->controllerInstance()->validate($data, $document);
        $this->checkAccess($docType, $data, $user, $current);

        return $this->transaction(function () use ($document, $docType, $data, $current, $user, $translations) {
            $document->fill($this->emptyToDefault($docType->table_name, $this->parentOnly($docType, $data)))->save();
            $this->saveRows($document, $data);
            $this->translations->save($docType, $document->getKey(), $translations);
            $docType->controllerInstance()->afterSave($document, false);
            $docType->controllerInstance()->afterChange($document, $current, $user);
            $document->refresh();

            // Field-by-field log of what really changed (spec §4.5).
            if ($changes = $this->audit->diff($docType, $current, $this->snapshot($document))) {
                $this->audit->record($document, Activity::Updated, $user, $changes);
            }

            return $document;
        });
    }

    public function submit(Document $document, ?User $user = null): Document
    {
        app(TenantAccess::class)->assertWritable();
        $docType = $this->ensureSubmittable($document);
        $user && $this->permissions->authorize($user, $docType, PermissionType::Submit);

        return $this->transaction(function () use ($document, $docType, $user) {
            $document = $this->lock($document);
            $this->ensureDraft($document, 'submit');

            // Validate everything again: defaults or metadata may have changed since the draft was saved.
            $data = $document->attributesToArray();
            foreach ($docType->tableFields() as $table) {
                $data[$table->fieldname] = $this->rows($document, $table->fieldname)->map->attributesToArray()->all();
            }
            $this->validate($docType, $data, $document->getKey());

            $controller = $docType->controllerInstance();
            $controller->validate($data, $document);
            $controller->beforeSubmit($document);
            $document->forceFill(['docstatus' => DocStatus::Submitted])->save();
            $controller->onSubmit($document);
            $this->audit->record($document, Activity::Submitted, $user);

            return $document->refresh();
        });
    }

    public function cancel(Document $document, ?User $user = null): Document
    {
        app(TenantAccess::class)->assertWritable();
        $docType = $this->ensureSubmittable($document);
        $user && $this->permissions->authorize($user, $docType, PermissionType::Cancel);

        return $this->transaction(function () use ($document, $docType, $user) {
            $document = $this->lock($document);

            if (Links::locked($docType->name, (int) $document->getKey())) {
                throw ValidationException::withMessages(['docstatus' => __(':doctype :name came over from ERPNext and is kept exactly as it was there, so it can\'t be cancelled. To correct it, make a new document, for example a return, a payment or a journal entry.', [
                    'doctype' => $docType->displayLabel(), 'name' => $document->name,
                ])]);
            }

            if ($document->docstatus !== DocStatus::Submitted) {
                throw ValidationException::withMessages(['docstatus' => __(':doctype :name is :status. Only submitted documents can be cancelled.', [
                    'doctype' => $docType->displayLabel(), 'name' => $document->name, 'status' => strtolower($document->docstatus->label()),
                ])]);
            }

            $controller = $docType->controllerInstance();
            $controller->beforeCancel($document);
            $document->forceFill(['docstatus' => DocStatus::Cancelled])->save();
            $controller->onCancel($document);
            $this->audit->record($document, Activity::Cancelled, $user);

            return $document->refresh();
        });
    }

    /**
     * A new draft copied from a cancelled document, numbered after it
     * (INV-0001 → INV-0001-1 → INV-0001-2), like ERPNext.
     */
    public function amend(Document $document, ?User $user = null): Document
    {
        app(TenantAccess::class)->assertWritable();
        $docType = $this->ensureSubmittable($document);
        $user && $this->permissions->authorize($user, $docType, PermissionType::Create);

        if ($document->docstatus !== DocStatus::Cancelled) {
            throw ValidationException::withMessages(['docstatus' => __('Only cancelled documents can be amended. Cancel :name first.', ['name' => $document->name])]);
        }

        return $this->transaction(function () use ($document, $docType, $user) {
            $copy = Document::for($docType);
            $copy->fill(Arr::except($document->getAttributes(), ['id', 'name', 'docstatus', 'amended_from', 'created_at', 'updated_at']));
            $copy->forceFill([
                'name' => $this->amendedName($docType, $document),
                'docstatus' => DocStatus::Draft,
                'amended_from' => $document->getKey(),
            ])->save();

            foreach ($docType->tableFields()->reject(fn (DocField $f) => $f->is_read_only) as $table) {
                $rows = $this->rows($document, $table->fieldname)
                    ->map(fn (Document $row) => Arr::except($row->getAttributes(), ['id', 'parent_id', 'created_at', 'updated_at']))
                    ->all();
                $this->saveRows($copy, [$table->fieldname => $rows]);
            }

            $this->audit->record($copy, Activity::Amended, $user, ['from' => $document->name, 'from_id' => $document->getKey()]);

            return $copy->refresh();
        });
    }

    /** Deletes a draft and its rows. Submitted and cancelled documents are never deleted (spec §6.1). */
    public function delete(Document $document, ?User $user = null): void
    {
        app(TenantAccess::class)->assertWritable();
        $this->ensureDraft($document, 'delete');
        $user && $this->permissions->authorize($user, $document->docType(), PermissionType::Delete);

        try {
            DB::transaction(function () use ($document, $user) {
                $document->docType()->controllerInstance()->beforeDelete($document, $user);
                $this->audit->record($document, Activity::Deleted, $user, ['title' => $document->title()]);
                foreach ($document->docType()->tableFields() as $table) {
                    $this->rowQuery($document, $table->fieldname)->delete();
                }
                $document->delete();
                $this->translations->forget($document->docType(), $document->getKey());
            });
        } catch (QueryException $e) {
            if ($e->getCode() !== '23503') { // foreign key violation
                throw $e;
            }

            throw ValidationException::withMessages(['id' => __(':doctype :title is used by other records, so it can\'t be deleted. Remove those references first, or keep it.', [
                'doctype' => $document->docType()->displayLabel(), 'title' => $document->title(),
            ])]);
        }
    }

    /**
     * A save, submit or cancel in one transaction. A total worked out from the
     * amounts (an amount times its exchange rate, say) can be too large for its
     * column even when each amount fits: say so instead of crashing.
     */
    private function transaction(callable $work): mixed
    {
        try {
            return DB::transaction($work);
        } catch (QueryException $e) {
            if ($e->getCode() !== '22003') { // numeric value out of range
                throw $e;
            }

            throw ValidationException::withMessages(['id' => __('A number on this document is too large to keep, perhaps an amount times its exchange rate. Check the amounts and quantities for extra zeros.')]);
        }
    }

    /** @return array<string, mixed> the document's values plus its rows, for comparing */
    private function snapshot(Document $document): array
    {
        $data = array_merge($document->attributesToArray(), $document->docType()->controllerInstance()->liveValues($document));

        foreach ($document->docType()->tableFields() as $table) {
            $data[$table->fieldname] = $this->rows($document, $table->fieldname)->map->attributesToArray()->all();
        }

        return $data;
    }

    /** @return Collection<int, Document> rows of one table field, in order */
    public function rows(Document $document, string $tableField): Collection
    {
        return $this->rowQuery($document, $tableField)->orderBy('idx')->get();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> validated data
     */
    public function validate(DocType $docType, array $data, mixed $ignoreId): array
    {
        [$rules, $messages, $attributes] = $this->rulesFor($docType, $ignoreId);

        foreach ($docType->tableFields() as $table) {
            $name = $table->fieldname;
            $attributes[$name] = $table->displayLabel();
            $rules[$name] = [$table->is_required ? 'required' : 'nullable', 'array'];
            $messages["{$name}.required"] = __(':attribute needs at least one row. Click "Add row".');

            [$childRules, $childMessages, $childAttributes] = $this->rulesFor($docType->childDocType($table), null);
            foreach ($childRules as $field => $fieldRules) {
                $rules["{$name}.*.{$field}"] = $fieldRules;
                // e.g. "Qty in row 2 of Items is required."
                $attributes["{$name}.*.{$field}"] = __(':field in row :position of :table', ['field' => $childAttributes[$field], 'table' => $table->displayLabel()]);
            }
            foreach ($childMessages as $key => $message) {
                $messages["{$name}.*.{$key}"] = $message;
            }
            $rules["{$name}.*.id"] = ['nullable', 'integer'];
        }

        return Validator::make($data, $rules, $messages + $this->messages(), $attributes)->validate();
    }

    /** @return array{0: array<string, list<mixed>>, 1: array<string, string>, 2: array<string, string>} */
    private function rulesFor(DocType $docType, mixed $ignoreId): array
    {
        $rules = $messages = $attributes = [];

        foreach ($docType->dataFields() as $field) {
            $name = $field->fieldname;
            $attributes[$name] = $field->displayLabel();
            $rules[$name] = $this->fieldRules($docType, $field, $ignoreId, $messages);
        }

        if ($docType->naming_rule === NamingRule::ManualOrSeries) {
            $rules['name'] = ['nullable', 'string', 'max:140', Rule::unique($docType->table_name, 'name')->ignore($ignoreId)];
            $attributes['name'] ??= __('ID');
        }

        return [$rules, $messages, $attributes];
    }

    /** @return list<mixed> */
    private function fieldRules(DocType $docType, DocField $field, mixed $ignoreId, array &$messages): array
    {
        $name = $field->fieldname;
        $rules = [$field->is_required ? 'required' : 'nullable', ...$field->fieldtype->rules($field->length)];

        if (in_array($field->fieldtype, [FieldType::Currency, FieldType::Float], true)) {
            $messages["{$name}.decimal"] = __(':attribute can have at most :places decimal places. Remove the extra digits.', [
                'places' => $field->fieldtype === FieldType::Currency ? 3 : 9,
            ]);
        }

        if ($field->fieldtype === FieldType::Select && $options = $field->selectOptions()) {
            $rules[] = Rule::in($options);
            $messages["{$name}.in"] = __(':attribute must be one of: :values. Choose one from the list.', ['values' => implode(', ', $options)]);
        }

        if ($field->fieldtype === FieldType::Link && $target = $field->linkTarget()) {
            $targetType = DocType::query()->where('name', $target)->first();
            if ($targetType) {
                // Link filters shape what the form offers; the doc type's controller gives the
                // precise message when an API or import sends something else.
                $rules[] = Rule::exists($targetType->table_name, 'id');
                $messages["{$name}.exists"] = __('The :target you chose for :attribute no longer exists. Choose another one from the list.', [
                    'target' => $targetType->displayLabel(),
                ]);
            }
        }

        if ($field->is_unique) {
            $rules[] = Rule::unique($docType->table_name, $name)->ignore($ignoreId);
            $messages["{$name}.unique"] = __(':attribute ":input" is already used by another :doctype. Enter a different value.', [
                'doctype' => $docType->displayLabel(),
            ]);
        }

        return $rules;
    }

    /** @return array<string, string> messages that say what failed and how to fix it */
    private function messages(): array
    {
        return [
            'required' => __(':attribute is required. Enter a value for it.'),
            'max.string' => __(':attribute can be at most :max characters; you entered more. Shorten it.'),
            'email' => __(':attribute must be an email address, for example name@company.com.'),
            'integer' => __(':attribute must be a whole number, for example 25.'),
            'numeric' => __(':attribute must be a number, for example 1500 or 1500.250.'),
            'date_format' => __(':attribute must be a date in the form YYYY-MM-DD, for example 2026-03-21.'),
            'date' => __(':attribute must be a valid date and time.'),
            'boolean' => __(':attribute must be Yes or No.'),
            'array' => __(':attribute must be a list of rows.'),
        ];
    }

    /** Saves child rows: rows with an id of this document are updated, new rows inserted, missing rows deleted. */
    private function saveRows(Document $parent, array $data): void
    {
        $docType = $parent->docType();

        foreach ($docType->tableFields() as $table) {
            if (! array_key_exists($table->fieldname, $data)) {
                continue;
            }

            $childType = $docType->childDocType($table);
            $columns = $childType->dataFields()->pluck('fieldname')->all();
            $existing = $this->rowQuery($parent, $table->fieldname)->get()->keyBy('id');
            $rows = array_values($data[$table->fieldname] ?? []);
            // First, so a new row can take a unique value a removed one had (a barcode typed again).
            $this->rowQuery($parent, $table->fieldname)->whereNotIn('id', array_filter(array_column($rows, 'id'), fn ($id) => $existing->has($id)))->delete();

            foreach ($rows as $i => $row) {
                $values = Arr::only($row, $columns) + [
                    'parent_type' => $docType->name,
                    'parent_id' => $parent->getKey(),
                    'parent_field' => $table->fieldname,
                    'idx' => $i + 1,
                ];

                $model = isset($row['id']) && $existing->has($row['id']) ? $existing->get($row['id']) : Document::for($childType);
                $model->forceFill($this->emptyToDefault($childType->table_name, $values))->save();
            }
        }
    }

    private function rowQuery(Document $parent, string $tableField)
    {
        $docType = $parent->docType();
        $childType = $docType->childDocType($docType->field($tableField));

        return Document::for($childType)->newQuery()
            ->where('parent_type', $docType->name)
            ->where('parent_id', $parent->getKey())
            ->where('parent_field', $tableField);
    }

    /**
     * A number or yes/no left empty (forms send it as null) takes its column's default when the
     * column can't be empty, e.g. an empty "Tax Withheld" saves as 0 instead of failing the insert.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function emptyToDefault(string $table, array $values): array
    {
        $defaults = self::$requiredDefaults[DB::connection()->getDatabaseName().'.'.$table] ??= collect(Schema::getColumns($table))
            ->filter(fn (array $c) => ! $c['nullable'] && $c['default'] !== null && preg_match('/^\(?\'?(-?\d+(\.\d+)?|true|false)\'?\)?(::[a-z ]+)?$/', (string) $c['default']))
            ->mapWithKeys(fn (array $c) => [$c['name'] => trim(preg_replace('/::[a-z ]+$/', '', (string) $c['default']), "()'")])
            ->all();

        foreach ($values as $column => $value) {
            if (($value === null || $value === '') && isset($defaults[$column])) {
                $values[$column] = match ($defaults[$column]) {
                    'true' => true, 'false' => false, default => $defaults[$column],
                };
            }
        }

        return $values;
    }

    /** @var array<string, array<string, string>> database.table => column => default, for columns that can't be empty */
    private static array $requiredDefaults = [];

    /** @param array<string, mixed> $data */
    private function parentOnly(DocType $docType, array $data): array
    {
        return Arr::except($data, $docType->tableFields()->pluck('fieldname')->all());
    }

    /** @param array<string, mixed> $input */
    private function writable(DocType $docType, array $input): array
    {
        // Digits are always 0-9 when stored (spec §4.4), whatever the caller: form, API, import or a copy.
        $input = Digits::normalize($input);

        $writable = $docType->dataFields()->reject(fn (DocField $f) => $f->is_read_only)->pluck('fieldname')->all();

        if ($docType->naming_rule === NamingRule::ManualOrSeries) {
            $writable[] = 'name';
        }

        $data = Arr::only($input, $writable);

        foreach ($docType->tableFields() as $table) {
            if (! array_key_exists($table->fieldname, $input) || $table->is_read_only) {
                continue;
            }

            $childType = $docType->childDocType($table);
            $childWritable = [...$childType->dataFields()->reject(fn (DocField $f) => $f->is_read_only)->pluck('fieldname')->all(), 'id'];
            $data[$table->fieldname] = array_map(fn ($row) => Arr::only((array) $row, $childWritable), array_values((array) $input[$table->fieldname]));
        }

        return $data;
    }

    /**
     * Restrictions (only allowed branches etc.) and backdating (spec §4.12):
     * a date in the past needs the "Use past dates" permission. On updates
     * the date is checked only when it changed.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $before
     */
    private function checkAccess(DocType $docType, array $data, ?User $user, ?array $before): void
    {
        if (! $user) {
            return;
        }

        $this->permissions->checkValues($docType, $data, $user);

        $dateField = $docType->date_field;
        if (! $dateField || blank($data[$dateField] ?? null)) {
            return;
        }

        $date = Carbon::parse($data[$dateField])->startOfDay();
        $changed = $before === null || ! Carbon::parse($before[$dateField] ?? now())->startOfDay()->equalTo($date);

        if ($changed && $date->lt(today()) && ! $this->permissions->can($user, $docType, PermissionType::Backdate)) {
            throw ValidationException::withMessages([$dateField => __(':field is in the past (:date). You can only use today or a later date; ask an administrator for the "Use past dates" permission on :doctype if you need to enter older documents.', [
                'field' => $docType->field($dateField)?->displayLabel() ?? $dateField,
                'date' => $date->toDateString(),
                'doctype' => $docType->displayLabel(),
            ])]);
        }
    }

    private function ensureDraft(Document $document, string $action): void
    {
        $docType = $document->docType();

        if (! $docType->is_submittable || $document->docstatus === DocStatus::Draft) {
            return;
        }

        $what = ['doctype' => $docType->displayLabel(), 'name' => $document->name];

        throw ValidationException::withMessages(['docstatus' => match (true) {
            $document->docstatus === DocStatus::Submitted && $action === 'delete' => __(':doctype :name is submitted, so it can\'t be deleted. Cancel it instead; cancelling reverses its entries.', $what),
            $document->docstatus === DocStatus::Submitted && $action === 'submit' => __(':doctype :name is already submitted.', $what),
            $document->docstatus === DocStatus::Submitted => __(':doctype :name is submitted, so it can\'t be changed. To correct it, cancel it and then amend it.', $what),
            $action === 'delete' => __(':doctype :name is cancelled. Cancelled documents are kept for the record and can\'t be deleted.', $what),
            default => __(':doctype :name is cancelled, so it can\'t be changed. Amend it to make a corrected copy.', $what),
        }]);
    }

    private function ensureSubmittable(Document $document): DocType
    {
        $docType = $document->docType();

        if (! $docType->is_submittable) {
            throw new \LogicException("Doc type {$docType->name} is not submittable.");
        }

        return $docType;
    }

    /** Re-reads the document with a row lock, so two people can't submit or cancel it at once. */
    private function lock(Document $document): Document
    {
        return Document::for($document->docType())->newQuery()->lockForUpdate()->findOrFail($document->getKey());
    }

    private function amendedName(DocType $docType, Document $document): string
    {
        $base = $document->amended_from && preg_match('/^(.*)-(\d+)$/', $document->name, $m) ? $m[1] : $document->name;
        $n = $document->amended_from && isset($m[2]) ? (int) $m[2] : 0;

        do {
            $name = $base.'-'.++$n;
        } while (Document::for($docType)->newQuery()->where('name', $name)->exists());

        return $name;
    }

    private function needsGeneratedName(DocType $docType, array $data): bool
    {
        return $docType->naming_rule === NamingRule::Series
            || ($docType->naming_rule === NamingRule::ManualOrSeries && blank($data['name'] ?? null));
    }

    private function companyFor(DocType $docType, array $input, ?User $user): ?Company
    {
        if (filled($input['company_id'] ?? null)) {
            return Company::query()->find($input['company_id']);
        }

        return $user?->currentCompany() ?? ($docType->is_company_scoped ? Company::query()->orderBy('id')->first() : null);
    }
}
