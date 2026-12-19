<?php

namespace App\Api;

use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;

/**
 * The OpenAPI 3.1 description of this company's API, built from its
 * metadata, so custom fields and doc types are documented the moment they
 * exist (spec §3: a clean, documented API).
 */
class OpenApiBuilder
{
    public function __construct(private readonly Permissions $permissions) {}

    /** @return array<string, mixed> */
    public function build(User $user): array
    {
        $paths = [
            '/auth/token' => [
                'post' => ['summary' => 'Sign in from an app: a token for 90 days', 'tags' => ['Account'], 'security' => [],
                    'description' => 'Email and password; with an authenticator app also `code` (or `recovery_code`). Five wrong tries lock the account for 15 minutes, as on the web.',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['email', 'password'], 'properties' => [
                        'email' => ['type' => 'string'], 'password' => ['type' => 'string'], 'code' => ['type' => 'string'], 'recovery_code' => ['type' => 'string'],
                        'device_name' => ['type' => 'string', 'description' => 'Shown in the person\'s API tokens list; default "Zanix Field"'],
                    ]]]]],
                    'responses' => ['201' => ['description' => '{token, expires_at, me}'], '422' => $this->error('Wrong email or password, code needed or wrong, or account locked')]],
                'delete' => ['summary' => 'Sign out: this token stops working', 'tags' => ['Account'], 'responses' => ['200' => ['description' => 'OK']]],
            ],
            '/me' => ['get' => ['summary' => 'Who is signed in: company, roles, restrictions (allowed companies, branches, warehouses, cash boxes; null = all) and permissions per document type', 'tags' => ['Account'], 'responses' => ['200' => ['description' => 'OK']]]],
            '/reports' => ['get' => ['summary' => 'Reports you can open, with their filters', 'tags' => ['Reports'], 'responses' => ['200' => ['description' => 'OK']]]],
            '/reports/{key}' => ['get' => ['summary' => 'Run a report: filters as query parameters, defaults for the rest; every row', 'tags' => ['Reports'],
                'parameters' => [['name' => 'key', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'example' => 'stock-balance']]],
                'responses' => ['200' => ['description' => '{key, label, filters, columns, rows, totals, currency}'], '404' => $this->error('No such report, or not yours to open'), '422' => $this->error('A filter is wrong')]]],
            '/doctypes' => ['get' => ['summary' => 'Document types you can see, with their fields', 'tags' => ['Metadata'], 'responses' => ['200' => ['description' => 'OK']]]],
        ];
        $schemas = [
            'Error' => ['type' => 'object', 'properties' => [
                'message' => ['type' => 'string', 'description' => 'What failed and how to fix it, in the request\'s language'],
                'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']], 'description' => 'Per field, e.g. "items.1.qty"'],
                'reference' => ['type' => 'string', 'description' => 'For unexpected errors: give this code to support'],
            ]],
        ];

        $docTypes = DocType::query()->with('fields')->where('is_child', false)->orderBy('id')->get()
            ->filter(fn (DocType $d) => $this->permissions->can($user, $d, PermissionType::Read));

        foreach ($docTypes as $docType) {
            $name = $docType->name;
            $schemas[$this->schemaName($docType)] = $this->schema($docType);
            $ref = ['$ref' => '#/components/schemas/'.$this->schemaName($docType)];
            $item = ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => $ref]]]];
            $errors = ['403' => $this->error('Missing permission'), '404' => $this->error('Not found or not accessible'), '422' => $this->error('Validation failed')];
            $tag = [$docType->displayLabel()];

            $paths["/{$name}"] = [
                'get' => ['summary' => "List {$docType->displayLabel()}", 'tags' => $tag, 'parameters' => $this->listParameters($docType),
                    'responses' => ['200' => ['description' => 'A page of records', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                        'data' => ['type' => 'array', 'items' => $ref], 'meta' => ['type' => 'object'], 'links' => ['type' => 'object'],
                    ]]]]]] + $errors],
                'post' => ['summary' => "Create a {$docType->displayLabel()}", 'tags' => $tag,
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $ref]]],
                    'responses' => ['201' => ['description' => 'Created', 'content' => $item]] + $errors],
            ];
            $paths["/{$name}/{id}"] = [
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                'get' => ['summary' => 'Read one, with its lines', 'tags' => $tag, 'responses' => ['200' => ['description' => 'OK', 'content' => $item]] + $errors],
                'patch' => ['summary' => 'Change a draft (send only the fields to change)', 'tags' => $tag,
                    'requestBody' => ['content' => ['application/json' => ['schema' => $ref]]],
                    'responses' => ['200' => ['description' => 'OK', 'content' => $item]] + $errors],
                'delete' => ['summary' => 'Delete a draft', 'tags' => $tag, 'responses' => ['204' => ['description' => 'Deleted']] + $errors],
            ];

            if ($docType->is_submittable) {
                foreach (['submit' => 'Submit (final; posts entries)', 'cancel' => 'Cancel (reverses entries; kept)', 'amend' => 'Amend a cancelled document into a new draft'] as $action => $summary) {
                    $paths["/{$name}/{id}/{$action}"] = ['post' => ['summary' => $summary, 'tags' => $tag,
                        'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                        'responses' => ['200' => ['description' => 'OK', 'content' => $item]] + $errors]];
                }
            }

            $paths["/{$name}/calculate"] = ['post' => ['summary' => 'Work out totals without saving (line amounts, taxes, outstanding ...)', 'tags' => $tag,
                'description' => 'Send the document as for create. `values` holds the worked-out fields, `fills` and `rowFills` the fields saving fills while empty, `labels` the names of links among them.',
                'requestBody' => ['content' => ['application/json' => ['schema' => $ref]]],
                'responses' => ['200' => ['description' => '{data: {values, fills, rowFills, labels}}']] + $errors]];
            $paths["/{$name}/{id}/actions"] = ['get' => ['summary' => 'Buttons you can press on it now (e.g. Add payment), with their questions', 'tags' => $tag,
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                'responses' => ['200' => ['description' => 'OK']] + $errors]];
            $paths["/{$name}/{id}/actions/{action}"] = ['post' => ['summary' => 'Press a button; answers as `data`', 'tags' => $tag,
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']], ['name' => 'action', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object']]]]]],
                'responses' => ['200' => ['description' => '{message, data, doctype, url}: the document to show next (it may be a new one, e.g. a payment)']] + $errors]];

            $paths["/{$name}/{id}/pdf"] = ['get' => ['summary' => 'PDF in any language', 'tags' => $tag, 'parameters' => [
                ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                ['name' => 'lang', 'in' => 'query', 'schema' => ['type' => 'string', 'example' => 'ckb']],
                ['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'integer'], 'description' => 'Print format id; default format otherwise'],
            ], 'responses' => ['200' => ['description' => 'PDF', 'content' => ['application/pdf' => new \stdClass]]]]];
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Zanix ERP API',
                'version' => 'v1',
                'description' => "Every document type of this company, with its custom fields.\n\n"
                    ."Authenticate with a personal API token: `Authorization: Bearer <token>` (your menu → API tokens), or sign in from an app with POST /auth/token.\n"
                    ."Amounts are exact decimal strings; dates are YYYY-MM-DD; links are record ids.\n"
                    .'Errors explain what failed and how to fix it, in the language of `Accept-Language` (en, ckb, ar).',
            ],
            'servers' => [['url' => url('/api/v1')]],
            'security' => [['bearer' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']],
                'schemas' => $schemas,
            ],
        ];
    }

    private function schemaName(DocType $docType): string
    {
        return str($docType->name)->studly()->toString();
    }

    /** @return array<string, mixed> */
    private function schema(DocType $docType): array
    {
        $properties = ['id' => ['type' => 'integer', 'readOnly' => true]];
        if ($docType->hasNameColumn()) {
            $properties['name'] = ['type' => 'string', 'description' => 'Document number', 'readOnly' => $docType->naming_rule->value === 'series'];
        }

        $required = [];
        foreach ($docType->dataFields() as $field) {
            $properties[$field->fieldname] = $this->property($field);
            if ($field->is_required && ! $field->is_read_only && $field->default_value === null) {
                $required[] = $field->fieldname;
            }
        }

        foreach ($docType->tableFields() as $table) {
            $child = $docType->childDocType($table);
            $rowProps = ['id' => ['type' => 'integer', 'description' => 'Send it back to keep a row when changing lines']];
            foreach ($child->dataFields() as $field) {
                $rowProps[$field->fieldname] = $this->property($field);
            }
            $properties[$table->fieldname] = ['type' => 'array', 'description' => $table->displayLabel(), 'items' => ['type' => 'object', 'properties' => $rowProps]];
        }

        if ($docType->is_submittable) {
            $properties['docstatus'] = ['type' => 'integer', 'enum' => [0, 1, 2], 'description' => '0 draft, 1 submitted, 2 cancelled', 'readOnly' => true];
            // Its own status field when it has one (e.g. "Unpaid"); otherwise the document's state.
            $properties['status'] ??= ['type' => 'string', 'enum' => ['draft', 'submitted', 'cancelled'], 'readOnly' => true];
        }

        return array_filter(['type' => 'object', 'description' => $docType->displayLabel(), 'properties' => $properties, 'required' => $required ?: null]);
    }

    /** @return array<string, mixed> */
    private function property(DocField $field): array
    {
        $property = match ($field->fieldtype) {
            FieldType::Int => ['type' => 'integer'],
            FieldType::Link => ['type' => 'integer', 'description' => "Id of a {$field->linkTarget()}"],
            FieldType::Currency => ['type' => 'string', 'format' => 'decimal', 'description' => 'Exact amount, up to 3 decimals', 'example' => '1500.250'],
            FieldType::Float => ['type' => 'string', 'format' => 'decimal'],
            FieldType::Check => ['type' => 'boolean'],
            FieldType::Date => ['type' => 'string', 'format' => 'date'],
            FieldType::Datetime => ['type' => 'string', 'format' => 'date-time'],
            FieldType::Email => ['type' => 'string', 'format' => 'email'],
            FieldType::Select => ['type' => 'string', 'enum' => $field->selectOptions()],
            default => ['type' => 'string', 'maxLength' => $field->length ?? $field->fieldtype->defaultLength()],
        };

        return array_filter($property + [
            'title' => $field->displayLabel(),
            'readOnly' => $field->is_read_only ?: null,
            'x-custom-field' => $field->is_custom ?: null,
        ], fn ($v) => $v !== null);
    }

    /** @return list<array<string, mixed>> */
    private function listParameters(DocType $docType): array
    {
        $filterable = $docType->dataFields()->filter(fn (DocField $f) => $f->is_indexed || $f->fieldtype === FieldType::Link)->pluck('fieldname')->all();

        return [
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
            ['name' => 'sort', 'in' => 'query', 'schema' => ['type' => 'string', 'example' => '-id'], 'description' => 'Comma-separated; "-" for descending. Indexed fields: '.implode(', ', $filterable)],
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'maximum' => DocumentQuery::MAX_PER_PAGE, 'default' => 25]],
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 1]],
            ['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'explode' => true, 'schema' => ['type' => 'object'],
                'description' => 'filter[field]=value, or filter[field][gte|gt|lte|lt|ne|in|null]=value. Fields: '.implode(', ', $filterable)],
        ];
    }

    private function error(string $description): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
    }
}
