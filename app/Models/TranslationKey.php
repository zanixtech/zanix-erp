<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/** One English string of the product. */
#[Fillable(['namespace', 'group', 'key', 'key_hash', 'source', 'source_hash', 'last_seen_at'])]
class TranslationKey extends Model
{
    use CentralConnection;

    protected $casts = ['last_seen_at' => 'datetime'];

    /** @return HasMany<Translation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(Translation::class);
    }

    /** Placeholders like :attribute that a translation must keep. */
    public function placeholders(): array
    {
        preg_match_all('/:([a-zA-Z_]+)/', $this->source, $m);

        return array_values(array_unique($m[1]));
    }
}
