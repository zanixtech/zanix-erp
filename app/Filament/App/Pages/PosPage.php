<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The POS screen (spec §6.4). Without an open shift it opens one; with one,
 * the till runs in the browser (resources/zanix/pos.js): scans are looked up
 * locally, carts can be held, and the server is called to price, pay, check
 * a price or refund.
 */
class PosPage extends Page
{
    protected string $view = 'filament.app.pages.pos';

    protected static ?string $slug = 'pos';

    protected Width|string|null $maxContentWidth = Width::Full;

    public ?int $profileId = null;

    public ?string $openingCash = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(Permissions::class)->can($user, DocType::named('sales_invoice'), PermissionType::Create)
            && app(Permissions::class)->can($user, DocType::named('pos_shift'), PermissionType::Create);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'pos';
    }

    public static function getNavigationSort(): ?int
    {
        return SidebarLayout::itemSort('pos');
    }

    public static function getNavigationGroup(): ?string
    {
        return DocType::moduleLabel('pos');
    }

    public static function getNavigationLabel(): string
    {
        return __('Point of Sale');
    }

    public function getTitle(): string|Htmlable
    {
        return $this->shift() ? '' : __('Open a shift');
    }

    public function mount(): void
    {
        $this->profileId = array_key_first($this->profiles());
    }

    /** @return array<int, string> the tills the cashier may use */
    public function profiles(): array
    {
        $allowed = app(Permissions::class)->allowedIds(auth()->user(), DocType::named('pos_profile'));

        return DB::table('pos_profiles')->where('is_enabled', true)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
            ->orderBy('profile_name')->pluck('profile_name', 'id')->all();
    }

    public function shift(): ?object
    {
        return DB::table('pos_shifts')->where(['cashier_id' => auth()->id(), 'docstatus' => 0])->orderByDesc('id')->first();
    }

    public function openShift(): void
    {
        try {
            app(DocumentService::class)->create(DocType::named('pos_shift'), ['pos_profile_id' => $this->profileId,
                'counts' => [['payment_method_id' => DB::table('pos_profiles')->where('id', $this->profileId)->value('cash_method_id'), 'opening_amount' => $this->openingCash ?: '0']]], auth()->user());
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return;
        }
        $this->redirect(static::getUrl());
    }

    /** What the browser till needs: the shift, the till, its methods, the calls it may make, and its words. */
    public function config(): array
    {
        $shift = $this->shift();
        $profile = DB::table('pos_profiles')->find($shift->pos_profile_id);
        $company = DB::table('companies')->find($shift->company_id);
        $currency = DB::table('currencies')->find($company->default_currency_id);
        $methods = DB::table('payment_methods')->whereIn('id', [$profile->cash_method_id, ...DB::table('pos_profile_methods')->where(['parent_type' => 'pos_profile', 'parent_id' => $profile->id])->orderBy('idx')->pluck('payment_method_id')])
            ->get(['id', 'method_name'])->sortBy(fn ($m) => (int) $m->id === (int) $profile->cash_method_id ? 0 : 1)->values();
        $route = fn (string $name, array $params = []) => route($name, ['subdomain' => request()->route('subdomain'), ...$params]);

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
                'customers' => $route('zanix.pos.customers'),
                'receipt' => $route('zanix.pos.receipt', ['invoice' => 0]),
                'shift' => EditDocument::getUrl(['doctype' => 'pos_shift', 'id' => $shift->id]),
                'offline' => $route('zanix.pos.offline', ['shift' => $shift->id]),
                'sw' => $route('zanix.pos.sw'),
            ],
            'company' => ['name' => $company->name, 'taxId' => $company->tax_id],
            'csrf' => csrf_token(),
            'rtl' => in_array(app()->getLocale(), ['ckb', 'ar'], true),
            't' => [
                'scan' => __('Scan or type a barcode, code or name'), 'cart' => __('Cart'), 'empty' => __('Scan an item to start.'),
                'item' => __('Item'), 'qty' => __('Qty'), 'price' => __('Price'), 'discount' => __('Disc. %'), 'amount' => __('Amount'),
                'total' => __('Total'), 'taxes' => __('Taxes'), 'toPay' => __('To pay'), 'customer' => __('Customer'), 'change' => __('Change'),
                'pay' => __('Pay'), 'hold' => __('Hold'), 'held' => __('Held'), 'newCart' => __('New cart'), 'priceCheck' => __('Price check'),
                'return' => __('Return'), 'closeShift' => __('Close shift'), 'notFound' => __('No item ":code".'), 'free' => __('free'),
                'noPrice' => __(':item has no price in this till\'s price list.'),
                'disabled' => __(':item is disabled.'), 'stock' => __('In stock here'), 'scanToCheck' => __('Scan the item to check its price.'),
                'referral' => __('Referral code'), 'points' => __('Points to spend'), 'pointsAvailable' => __('points available'),
                'searchCustomer' => __('Search customers'), 'complete' => __('Complete sale'), 'paid' => __('Paid'), 'left' => __('Left to pay'),
                'pin' => __('Manager PIN'), 'pinNeeded' => __('A manager must approve this:'), 'approve' => __('Approve'), 'cancel' => __('Cancel'),
                'receiptNo' => __('Scan the receipt or type the sale number'), 'find' => __('Find'), 'returnQty' => __('Return'), 'refundWith' => __('Refund with'),
                'refund' => __('Refund'), 'refunded' => __('Refunded :amount.'), 'sold' => __('Sale :name done.'), 'heldWarn' => __(':count carts are on hold. Close the shift anyway?'),
                'catalogueReady' => __(':count items ready'), 'loading' => __('Loading items…'), 'offline' => __('No connection'), 'remove' => __('Remove'),
                'keys' => __('F2 price check · F4 hold · F8 return · F9 pay · Esc back'),
                'scanSerial' => __('Scan the serial number of :item'), 'serialNotHere' => __(':serial isn\'t a serial number of :item in stock here.'),
                'serialTwice' => __(':serial is already in the cart.'), 'noReceipt' => __('No receipt'), 'scanReturned' => __('Scan what comes back'),
                'batchNeedsReceipt' => __(':item is a batch item: its return needs the receipt.'),
                'formPinInstruction' => __('Ask a manager to type their approval PIN in "Manager PIN", save, then submit again.'),
                'offlineMode' => __('selling in cash; sales are kept here and sent when the internet is back'),
                'waiting' => __(':count offline sales waiting to be sent'), 'offlineCashOnly' => __('Offline, sales are cash only. Take cash, or wait for the connection.'),
                'offlineNoExtras' => __('Referral codes and loyalty points need the connection. Remove them, or wait.'),
                'offlineSold' => __('Offline sale :code kept on this till; it is sent when the internet is back.'),
                'offlineStoreFailed' => __('This browser couldn\'t keep the sale. Don\'t give the goods; try again or use another till.'),
                'offlineReceipt' => __('Offline sale'), 'keepReceipt' => __('Keep this receipt for returns.'), 'taxId' => __('Tax ID'),
                'offlineHeld' => __('Offline sale :code couldn\'t be recorded and is held for a manager: :error'),
                'offlineSignIn' => __('Sign in again to send the :count offline sales.'), 'offlineNoReturns' => __('Returns need the connection.'),
                'offlineWaiting' => __(':count offline sales still have to be sent. The shift can close once they are (the internet must be back).'),
            ],
        ];
    }
}
