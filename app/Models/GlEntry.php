<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of the general ledger. Never edited or deleted: cancelling adds a reversal (spec §6.1). */
#[Fillable(['company_id', 'posting_date', 'fiscal_year_id', 'account_id', 'cost_center_id', 'debit', 'credit', 'account_currency_id',
    'debit_in_account_currency', 'credit_in_account_currency', 'exchange_rate', 'voucher_type', 'voucher_id', 'voucher_no',
    'voucher_detail_id', 'remarks', 'is_cancelled', 'created_by', 'party_type', 'party_id'])]
class GlEntry extends Model
{
    public const UPDATED_AT = null;

    protected $casts = ['posting_date' => 'date', 'is_cancelled' => 'boolean', 'debit' => 'decimal:3', 'credit' => 'decimal:3',
        'debit_in_account_currency' => 'decimal:3', 'credit_in_account_currency' => 'decimal:3', 'exchange_rate' => 'decimal:9'];

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
