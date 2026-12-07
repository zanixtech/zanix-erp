<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A customer's print template for one doc type (spec §4.6). */
#[Fillable(['doc_type_id', 'name', 'template', 'css', 'paper', 'orientation', 'is_default'])]
class PrintFormat extends Model
{
    public const PAPERS = ['A4' => 'A4', 'A5' => 'A5', 'Letter' => 'Letter', '80mm' => '80 mm receipt'];

    protected $casts = ['is_default' => 'boolean'];

    /** The template a new print format starts from. */
    public static function starterTemplate(): string
    {
        return (string) file_get_contents(resource_path('print/starter.twig'));
    }

    /** Only one default per document type: making this one the default unsets the others. */
    public function keepOneDefault(): void
    {
        if ($this->is_default) {
            self::query()->where('doc_type_id', $this->doc_type_id)->whereKeyNot($this->id)->update(['is_default' => false]);
        }
    }

    /** @return BelongsTo<DocType, $this> */
    public function docType(): BelongsTo
    {
        return $this->belongsTo(DocType::class);
    }
}
