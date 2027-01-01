<?php

namespace App\Http\Controllers;

use App\Metadata\DataTranslations;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Pos\PosCatalogue;
use App\Pos\PosSales;
use App\Printing\Money;
use App\Support\Code128;
use App\Support\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The POS screen's calls (spec §6.4). Every call but the catalogue needs the cashier's own open shift. */
class PosController
{
    public function catalogue(Request $request, string $subdomain, int $profile, PosCatalogue $catalogue): JsonResponse
    {
        $profile = DB::table('pos_profiles')->where('is_enabled', true)->find($profile);
        abort_unless($profile && app(Permissions::class)->can($this->user($request), DocType::named('sales_invoice'), PermissionType::Create), 404);

        return response()->json($catalogue->build($profile, app()->getLocale(), $request->query('since')));
    }

    /** Customers to choose at the till. */
    public function customers(Request $request, string $subdomain): JsonResponse
    {
        abort_unless(app(Permissions::class)->can($this->user($request), DocType::named('customer'), PermissionType::Read), 404);

        return response()->json(collect(app(LinkOptions::class)->search('customer', (string) $request->query('q')))->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()->take(20));
    }

    public function quote(Request $request, string $subdomain, int $shift, PosSales $sales): JsonResponse
    {
        return response()->json($sales->quote($this->shift($request, $shift), $request->all()));
    }

    public function checkout(Request $request, string $subdomain, int $shift, PosSales $sales): JsonResponse
    {
        $request->validate(['client_id' => ['required', 'uuid'], 'lines' => ['required', 'array', 'min:1']], ['lines.required' => __('The cart is empty.')]);
        ['invoice' => $invoice, 'change' => $change] = $sales->checkout($this->shift($request, $shift), $request->all(), $this->user($request));

        return response()->json(['id' => $invoice->getKey(), 'name' => $invoice->name, 'grand_total' => (string) $invoice->grand_total, 'change' => $change,
            'receipt_url' => route('zanix.pos.receipt', ['subdomain' => $subdomain, 'invoice' => $invoice->getKey(), 'change' => $change])]);
    }

    /** Sales made while the till was offline, sent when it is back; a closed shift still takes its own. */
    public function offline(Request $request, string $subdomain, int $shift, PosSales $sales): JsonResponse
    {
        $request->validate(['client_id' => ['required', 'uuid'], 'lines' => ['required', 'array', 'min:1'], 'sold_at' => ['required', 'date']]);

        return response()->json($sales->syncOffline($this->shift($request, $shift, allowClosed: true), $request->all()));
    }

    public function price(Request $request, string $subdomain, int $shift, int $item, PosSales $sales): JsonResponse
    {
        return response()->json($sales->priceCheck($this->shift($request, $shift), $item, $request->integer('uom') ?: null));
    }

    public function sale(Request $request, string $subdomain, int $shift, PosSales $sales): JsonResponse
    {
        return response()->json($sales->sale($this->shift($request, $shift), (string) $request->query('number')));
    }

    /** What the chosen lines come to, shown on the Refund button. */
    public function refundQuote(Request $request, string $subdomain, int $shift, PosSales $sales): JsonResponse
    {
        return response()->json($sales->refundQuote($this->shift($request, $shift), $request->all()));
    }

    public function refund(Request $request, string $subdomain, int $shift, PosSales $sales): JsonResponse
    {
        $request->validate(['client_id' => ['required', 'uuid'], 'invoice_id' => ['required_unless:without_receipt,true', 'nullable', 'integer']]);
        $return = $sales->refund($this->shift($request, $shift), $request->all(), $this->user($request));

        return response()->json(['id' => $return->getKey(), 'name' => $return->name, 'grand_total' => (string) $return->grand_total]);
    }

    /** An 80 mm receipt for the browser to print, with the sale number as a barcode for returns. */
    public function receipt(Request $request, string $subdomain, int $invoice): View
    {
        $user = $this->user($request);
        $type = DocType::named('sales_invoice');
        abort_unless(app(Permissions::class)->can($user, $type, PermissionType::Read) && app(Permissions::class)->canSee($user, $type, $invoice), 404);
        $doc = Document::for($type)->newQuery()->where('docstatus', 1)->findOrFail($invoice);
        $currency = DB::table('currencies')->find($doc->currency_id);
        $money = fn ($v) => Money::format((string) $v, (int) ($currency->fraction_digits ?? 0));

        return view('pos.receipt', [
            'invoice' => $doc, 'money' => $money, 'currency' => $currency->code ?? '',
            'company' => DB::table('companies')->find($doc->company_id),
            'lines' => DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $doc->getKey()])->orderBy('idx')->get(),
            // Named only when it isn't the stock unit: "2 Set × 50,000".
            'units' => DB::table('sales_invoice_items as l')->join('items as i', 'i.id', '=', 'l.item_id')->join('uoms as u', 'u.id', '=', 'l.uom_id')
                ->where(['l.parent_type' => 'sales_invoice', 'l.parent_id' => $doc->getKey()])->whereColumn('l.uom_id', '<>', 'i.stock_uom_id')->get(['l.id', 'u.id as uom_id', 'u.uom_name'])
                ->mapWithKeys(fn ($u) => [$u->id => DataTranslations::map('uom', 'uom_name')[(int) $u->uom_id] ?? $u->uom_name])->all(),
            'taxes' => DB::table('invoice_taxes')->where(['parent_type' => 'sales_invoice', 'parent_id' => $doc->getKey()])->orderBy('idx')->get(),
            'payments' => DB::table('payment_entry_lines as l')->join('payment_entries as p', fn ($j) => $j->on('p.id', '=', 'l.parent_id')->where('l.parent_type', 'payment_entry'))
                ->join('payment_methods as m', 'm.id', '=', 'l.payment_method_id')->where(['p.paid_with_type' => 'sales_invoice', 'p.paid_with_id' => $doc->getKey(), 'p.docstatus' => 1])
                ->get(['m.method_name', 'l.amount']),
            'change' => Decimal::is($request->query('change')) ? (string) $request->query('change') : '0',
            'barcode' => Code128::svg($doc->name),
            'cashier' => DB::table('pos_shifts')->where('id', $doc->pos_shift_id)->value('cashier'),
            'rtl' => in_array(app()->getLocale(), ['ckb', 'ar'], true),
        ]);
    }

    private function user(Request $request): User
    {
        return $request->user();
    }

    /** The cashier's own shift, still open. */
    private function shift(Request $request, int $id, bool $allowClosed = false): object
    {
        $shift = DB::table('pos_shifts')->find($id);
        abort_unless($shift && (int) $shift->cashier_id === $this->user($request)->getKey(), 404);
        if ((int) $shift->docstatus !== 0 && ! ($allowClosed && (int) $shift->docstatus === 1)) {
            throw ValidationException::withMessages(['shift' => __('Shift :shift is closed. Open a new shift to sell.', ['shift' => $shift->name])]);
        }

        return $shift;
    }
}
