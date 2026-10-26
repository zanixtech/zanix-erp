<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/** A string in one language, written by a person (or shipped with Laravel/Filament). */
#[Fillable(['translation_key_id', 'locale', 'value', 'source_hash', 'origin', 'updated_by'])]
class Translation extends Model
{
    use CentralConnection;

    public const FILE = 'file';

    public const MANUAL = 'manual';

    /** @return BelongsTo<TranslationKey, $this> */
    public function key(): BelongsTo
    {
        return $this->belongsTo(TranslationKey::class, 'translation_key_id');
    }
}
