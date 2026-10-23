<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A numbering pattern for one doc type, for one company or for all companies
 * (company_id null). Patterns use ERPNext syntax, e.g. "INV-.YYYY.-.####".
 */
#[Fillable(['doc_type_id', 'company_id', 'pattern', 'is_default'])]
class NamingSeries extends Model
{
    protected $table = 'naming_series';

    protected $casts = ['is_default' => 'boolean'];

    /** @return BelongsTo<DocType, $this> */
    public function docType(): BelongsTo
    {
        return $this->belongsTo(DocType::class);
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
