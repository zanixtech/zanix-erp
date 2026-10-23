<?php

namespace App\Metadata;

use App\Models\Company;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates and updates documents of any doc type from metadata: input
 * cleaning, defaults, validation with field-level messages (spec §4.10) and
 * numbering. Used by the generic Filament pages and, later, the API.
 */
class DocumentService
{
    public function __construct(
        private readonly NamingSeriesGenerator $naming,
        private readonly FieldDefaults $defaults,
    ) {}

    /** @param array<string, mixed> $input */
    public function create(DocType $docType, array $input, ?User $user = null, ?string $namingPattern = null): Document
    {
        $company = $this->companyFor($docType, $input, $user);
        $data = array_merge(
            $this->defaults->for($docType, $user, $company),
            $this->writable($docType, $input),
        );

        $data = $this->validate($docType, $data, null);

        return DB::transaction(function () use ($docType, $data, $company, $namingPattern) {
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
            }

            $document = Document::for($docType);
            $document->fill($data)->save();

            return $document->refresh();
        });
    }

    /** @param array<string, mixed> $input */
    public function update(Document $document, array $input): Document
    {
        $docType = $document->docType();
        $changes = $this->writable($docType, $input);

        // The document number of a series doc type never changes after creation.
        if ($docType->naming_rule === NamingRule::Series) {
            unset($changes['name']);
        }

        $data = $this->validate($docType, array_merge($document->attributesToArray(), $changes), $document->getKey());

        return DB::transaction(function () use ($document, $data, $changes) {
            $document->fill(Arr::only($data, array_keys($changes)))->save();

            return $document->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> validated data
     */
    public function validate(DocType $docType, array $data, mixed $ignoreId): array
    {
        $rules = $attributes = $messages = [];

        foreach ($docType->dataFields() as $field) {
            $name = $field->fieldname;
            $attributes[$name] = $field->displayLabel();
            $rules[$name] = $this->rulesFor($docType, $field, $ignoreId, $messages);
        }

        if ($docType->naming_rule === NamingRule::ManualOrSeries) {
            $rules['name'] = ['nullable', 'string', 'max:140', Rule::unique($docType->table_name, 'name')->ignore($ignoreId)];
            $attributes['name'] ??= __('ID');
        }

        return Validator::make($data, $rules, $messages + $this->messages(), $attributes)->validate();
    }

    /** @return list<mixed> */
    private function rulesFor(DocType $docType, DocField $field, mixed $ignoreId, array &$messages): array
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
        ];
    }

    /** @param array<string, mixed> $input */
    private function writable(DocType $docType, array $input): array
    {
        $writable = $docType->dataFields()->reject(fn (DocField $f) => $f->is_read_only)->pluck('fieldname')->all();

        if ($docType->naming_rule === NamingRule::ManualOrSeries) {
            $writable[] = 'name';
        }

        return Arr::only($input, $writable);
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
