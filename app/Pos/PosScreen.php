<?php

namespace App\Pos;

use App\Frontend\ReactUrl;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Facades\DB;

/**
 * The POS screen (spec §6.4): who may use it, the tills a cashier may open,
 * opening a shift, and what the browser till needs once a shift is open.
 */
final class PosScreen
{
    public static function canUse(mixed $user): bool
    {
        return $user instanceof User
            && app(Permissions::class)->can($user, DocType::named('sales_invoice'), PermissionType::Create)
            && app(Permissions::class)->can($user, DocType::named('pos_shift'), PermissionType::Create);
    }

    /** @return array<int, string> the tills the cashier may use */
    public static function profiles(User $user): array
    {
        $allowed = app(Permissions::class)->allowedIds($user, DocType::named('pos_profile'));

        return DB::table('pos_profiles')->where('is_enabled', true)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
            ->orderBy('profile_name')->pluck('profile_name', 'id')->all();
    }

    /** The cashier's open shift, if any. */
    public static function shift(User $user): ?object
    {
        return DB::table('pos_shifts')->where(['cashier_id' => $user->id, 'docstatus' => 0])->orderByDesc('id')->first();
    }

    /** Opens a shift on a till with the cash counted in the drawer; DocumentService says what is wrong. */
    public static function openShift(User $user, ?int $profileId, ?string $openingCash): void
    {
        app(DocumentService::class)->create(DocType::named('pos_shift'), ['pos_profile_id' => $profileId,
            'counts' => [['payment_method_id' => DB::table('pos_profiles')->where('id', $profileId)->value('cash_method_id'), 'opening_amount' => $openingCash ?: '0']]], $user);
    }

    /**
     * What the browser till needs: the shift, the till, its methods and the calls it may make.
     *
     * @return array<string, mixed>
     */
    public static function config(object $shift, string $subdomain): array
    {
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);
        $company = DB::table('companies')->find($shift->company_id);
        $currency = DB::table('currencies')->find($company->default_currency_id);
        $methods = DB::table('payment_methods')->whereIn('id', [$profile->cash_method_id, ...DB::table('pos_profile_methods')->where(['parent_type' => 'pos_profile', 'parent_id' => $profile->id])->orderBy('idx')->pluck('payment_method_id')])
            ->get(['id', 'method_name'])->sortBy(fn ($m) => (int) $m->id === (int) $profile->cash_method_id ? 0 : 1)->values();
        $route = fn (string $name, array $params = []) => route($name, ['subdomain' => $subdomain, ...$params]);

        return [
            'shift' => ['id' => (int) $shift->id, 'name' => $shift->name],
            'profile' => ['id' => (int) $profile->id, 'name' => $profile->profile_name, 'walkInId' => $profile->customer_id ? (int) $profile->customer_id : null,
                'walkInName' => $profile->customer_id ? DB::table('customers')->where('id', $profile->customer_id)->value('customer_name') : __('Walk-in')],
            'methods' => $methods->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->method_name, 'cash' => (int) $m->id === (int) $profile->cash_method_id])->all(),
            'decimals' => (int) ($currency->fraction_digits ?? 0), 'currency' => $currency->code ?? '',
            'urls' => [
                'catalogue' => $route('zanix.pos.catalogue', ['profile' => $profile->id]),
                'quote' => $route('zanix.pos.quote', ['shift' => $shift->id]),
                'checkout' => $route('zanix.pos.checkout', ['shift' => $shift->id]),
                'price' => $route('zanix.pos.price', ['shift' => $shift->id, 'item' => 0]),
                'sale' => $route('zanix.pos.sale', ['shift' => $shift->id]),
                'refund' => $route('zanix.pos.refund', ['shift' => $shift->id]),
                'refundQuote' => $route('zanix.pos.refund-quote', ['shift' => $shift->id]),
                'customers' => $route('zanix.pos.customers'),
                'receipt' => $route('zanix.pos.receipt', ['invoice' => 0]),
                'shift' => ReactUrl::to('d/pos_shift/'.$shift->id),
                'offline' => $route('zanix.pos.offline', ['shift' => $shift->id]),
                'sw' => $route('zanix.pos.sw'),
            ],
            'company' => ['name' => $company->name, 'taxId' => $company->tax_id],
            'csrf' => csrf_token(),
        ];
    }
}
