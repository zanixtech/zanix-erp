<?php

namespace App\Models;

use App\Metadata\DataTranslations;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An account of a company's chart (spec §6.1). Written through DocumentService; read here for posting and reports. */
#[Fillable(['company_id', 'account_number', 'account_name', 'parent_account_id', 'root_type', 'account_type', 'is_group', 'account_currency_id', 'is_enabled'])]
class Account extends Model
{
    protected $casts = ['is_group' => 'boolean', 'is_enabled' => 'boolean'];

    /** @return BelongsTo<Account, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_account_id');
    }

    public function label(): string
    {
        return trim(($this->account_number ? $this->account_number.' · ' : '').$this->displayName());
    }

    /** The name in the user's language (spec §4.3): its translation, or the name as saved. */
    public function displayName(): string
    {
        return DataTranslations::map('account', 'account_name')[$this->getKey()] ?? (string) $this->account_name;
    }
}
