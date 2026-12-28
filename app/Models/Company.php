<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A company inside a tenant; one tenant can hold several (spec §4.1). */
#[Fillable(['name', 'abbreviation', 'default_currency_id', 'tax_id', 'address', 'phone', 'email', 'default_cost_center_id', 'chart_template', 'retained_earnings_account_id', 'stock_valuation_method', 'allow_negative_stock', 'default_inventory_account_id', 'stock_adjustment_account_id', 'default_cogs_account_id', 'opening_stock_account_id', 'default_receivable_account_id', 'default_payable_account_id', 'default_income_account_id', 'taxes_enabled', 'stock_surplus_account_id', 'exchange_gain_account_id', 'exchange_loss_account_id', 'uses_delivery_notes', 'uses_purchase_receipts', 'stock_received_not_billed_account_id', 'cheques_received_account_id', 'cheques_issued_account_id', 'visit_distance', 'visit_required'])]
class Company extends Model
{
    /** @return BelongsTo<Currency, $this> */
    public function defaultCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'default_currency_id');
    }
}
