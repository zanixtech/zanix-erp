<?php

namespace App\Accounting;

use App\Models\DocType;
use Illuminate\Support\Facades\DB;

/** Where an account is set as a default, in words for a message, and whether it may be in another currency there. */
final class AccountUse
{
    /** The company default or payment method fee account this account is, e.g. "Sales Account of Acme Trading". */
    public static function asDefault(int $accountId): ?string
    {
        foreach (DocType::named('company')->fields->where('options', 'account') as $field) {
            if ($company = DB::table('companies')->where($field->fieldname, $accountId)->value('name')) {
                return self::words($field->displayLabel(), $company);
            }
        }
        $method = DB::table('payment_methods')->where('fee_account_id', $accountId)->value('method_name');

        return $method ? self::words(__('Fee Account'), $method) : null;
    }

    /** As asDefault(), plus the receivable accounts of customers and territories: all are posted in the company's currency. */
    public static function inCompanyCurrency(int $accountId): ?string
    {
        if ($use = self::asDefault($accountId)) {
            return $use;
        }
        $customer = DB::table('customer_accounts')->join('customers', 'customers.id', '=', 'customer_accounts.parent_id')
            ->where(['customer_accounts.parent_type' => 'customer', 'customer_accounts.receivable_account_id' => $accountId])->value('customers.customer_name');
        $territory = $customer ? null : DB::table('territory_accounts')->join('territories', 'territories.id', '=', 'territory_accounts.parent_id')
            ->where(['territory_accounts.parent_type' => 'territory', 'territory_accounts.receivable_account_id' => $accountId])->value('territories.territory_name');

        return $customer || $territory ? self::words(__('Receivable Account'), $customer ?: $territory) : null;
    }

    /** Whether the account is kept in another currency than its company's. */
    public static function isForeign(int $accountId): bool
    {
        return DB::table('accounts')->join('companies', 'companies.id', '=', 'accounts.company_id')->where('accounts.id', $accountId)
            ->whereNotNull('accounts.account_currency_id')->whereColumn('accounts.account_currency_id', '<>', 'companies.default_currency_id')->exists();
    }

    private static function words(string $account, string $owner): string
    {
        return __(':account of :owner', ['account' => $account, 'owner' => $owner]);
    }
}
