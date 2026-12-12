<?php

namespace App\Portal;

use App\Models\DocType;
use App\Models\Document;
use App\Models\PortalUser;
use App\Printing\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A customer's invoices in the portal (spec §6.3): only that customer's
 * submitted invoices, what is owed, and amounts in the invoice's currency.
 * The React screen and the Filament page (until phase 6) share it.
 */
final class PortalInvoices
{
    /** Only this customer's submitted invoices: never anyone else's. */
    public function query(PortalUser $user): Builder
    {
        return Document::for(DocType::named('sales_invoice'))->newQuery()
            ->where(['sales_invoices.customer_id' => $user->customer_id, 'sales_invoices.docstatus' => 1]);
    }

    /** One line per currency: what is owed and how much of it is overdue; or thanks when nothing is. */
    public function summary(PortalUser $user): string
    {
        $owed = $this->query($user)->where('outstanding_amount', '>', 0)->join('currencies', 'currencies.id', '=', 'sales_invoices.currency_id')
            ->groupBy('currencies.code', 'currencies.fraction_digits')->selectRaw('currencies.code, currencies.fraction_digits, sum(outstanding_amount) as owed, '
                .'sum(case when due_date < ? then outstanding_amount else 0 end) as overdue', [now()->toDateString()])->get();

        return $owed->isEmpty() ? __('Nothing is owed. Thank you!')
            : $owed->map(fn ($r) => __('Owed: :owed :currency (overdue: :overdue).', ['owed' => Money::format((string) $r->owed, (int) $r->fraction_digits),
                'currency' => $r->code, 'overdue' => Money::format((string) $r->overdue, (int) $r->fraction_digits)]))->join(' ');
    }

    public function company(Document $invoice): ?string
    {
        return DB::table('companies')->where('id', $invoice->company_id)->value('name');
    }

    public function money(Document $invoice, string $amount): string
    {
        $currency = DB::table('currencies')->where('id', $invoice->currency_id)->first(['code', 'fraction_digits']);

        return Money::format($amount, (int) ($currency->fraction_digits ?? 0)).' '.($currency->code ?? '');
    }
}
