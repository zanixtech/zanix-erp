<?php

namespace App\Metadata;

use App\Models\DocType;
use App\Models\Document;
use Illuminate\Support\Facades\DB;

/**
 * Values per language for translatable fields (spec §4.3). The document keeps
 * its main value; a language without its own value falls back to it.
 */
class DataTranslations
{
    /** @var array<string, array<int, string>> per request: "tenant|doctype|field|locale" => id => value */
    private static array $maps = [];

    /**
     * Every translated value of one field in one language, loaded once per
     * request (lists, reports and the chart of accounts show many at once).
     *
     * @return array<int, string> id => value
     */
    public static function map(string $docType, string $field, ?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $key = (tenancy()->initialized ? tenant()->getTenantKey() : '').'|'.$docType.'|'.$field.'|'.$locale;

        return self::$maps[$key] ??= DB::table('data_translations')->where(['doc_type' => $docType, 'fieldname' => $field, 'locale' => $locale])
            ->pluck('value', 'doc_id')->mapWithKeys(fn ($v, $id) => [(int) $id => (string) $v])->all();
    }

    public static function flush(): void
    {
        self::$maps = [];
    }

    /** @return array<string, array<string, string>> fieldname => locale => value */
    public function for(DocType $docType, int $id): array
    {
        $map = [];
        foreach (DB::table('data_translations')->where(['doc_type' => $docType->name, 'doc_id' => $id])->get() as $row) {
            $map[$row->fieldname][$row->locale] = $row->value;
        }

        return $map;
    }

    /** @param  array<string, array<string, ?string>>  $values  fieldname => locale => value (empty removes it) */
    public function save(DocType $docType, int $id, array $values): void
    {
        $allowed = $docType->dataFields()->where('is_translatable', true)->pluck('fieldname')->all();

        foreach ($values as $field => $byLocale) {
            if (! in_array($field, $allowed, true) || ! is_array($byLocale)) {
                continue;
            }
            foreach ($byLocale as $locale => $value) {
                $key = ['doc_type' => $docType->name, 'doc_id' => $id, 'fieldname' => $field, 'locale' => (string) $locale];
                if (blank($value)) {
                    DB::table('data_translations')->where($key)->delete();
                } else {
                    DB::table('data_translations')->updateOrInsert($key, ['value' => trim((string) $value), 'source' => null, 'updated_at' => now(), 'created_at' => now()]); // typed by a person: kept
                }
            }
        }
        self::$maps = [];
    }

    /** The field's value in $locale, or the main value. */
    public function value(DocType $docType, Document $document, string $field, ?string $locale = null): mixed
    {
        $main = $document->getAttribute($field);
        if (! $docType->field($field)?->is_translatable) {
            return $main;
        }

        return DB::table('data_translations')->where(['doc_type' => $docType->name, 'doc_id' => $document->getKey(), 'fieldname' => $field, 'locale' => $locale ?? app()->getLocale()])
            ->value('value') ?? $main;
    }

    /** @return list<int> ids whose translated values contain $search */
    public function matching(DocType $docType, string $search): array
    {
        return DB::table('data_translations')->where('doc_type', $docType->name)
            ->where('value', 'ilike', '%'.addcslashes($search, '%_\\').'%')->distinct()->pluck('doc_id')->map(fn ($id) => (int) $id)->all();
    }

    public function forget(DocType $docType, int $id): void
    {
        self::$maps = [];
        DB::table('data_translations')->where(['doc_type' => $docType->name, 'doc_id' => $id])->delete();
    }
}
