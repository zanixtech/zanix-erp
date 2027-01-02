<?php

namespace App\Selling\Controllers;

use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\Forms\Input;
use App\Inventory\Bundles;
use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\NewCustomers;
use App\Selling\PartyAccounts;
use App\Selling\PriceLookup;
use App\Selling\PricingRules;
use App\Selling\QuotationScreen;
use App\Selling\SellingChain;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quotation (spec §6.3): an offer to a customer, or to someone who isn't one yet. It waits for their answer until
 * its last day; when they say yes it becomes an order or, for a contractor, straight an invoice.
 */
class QuotationController extends TransactionController
{
    use SellsGoods;

    /** How long an offer is good for. */
    public const VALID_FOR = ['7 days', '15 days', '30 days', 'On a date'];

    /** Why a customer refused. */
    public const REASONS = ['Price too high', 'Bought from someone else', 'They do not need it now', 'Delivery too slow'];

    /** "Give 7 more days". */
    private const MORE_DAYS = 7;

    public function prepare(array $data): array
    {
        $approving = filled($data['approval_pin'] ?? null);
        $data['new_customer_name'] = filled($data['customer_id'] ?? null) ? null : (trim((string) ($data['new_customer_name'] ?? '')) ?: null);
        $data['new_customer_phone'] = $data['new_customer_name'] === null ? null : ($data['new_customer_phone'] ?? null);

        return $this->keepApproval($this->withSalesPerson($this->prepareLines($this->validUntil($data))), $approving);
    }

    /** "7 days" follows the offer's date; a last day given alone is a date of its own. */
    private function validUntil(array $data): array
    {
        if (blank($data['valid_for'] ?? null)) {
            $data['valid_for'] = filled($data['valid_till'] ?? null) ? 'On a date' : null;
        }
        if (($days = (int) ($data['valid_for'] ?? 0)) > 0) {
            $data['valid_till'] = Carbon::parse($data['posting_date'] ?? now())->addDays($days)->toDateString();
        }

        return $data;
    }

    public function newValues(): array
    {
        return ['valid_for' => '15 days'];
    }

    public function validate(array $data, ?Document $existing): void
    {
        $this->validateAsTyped($data, $existing);
    }

    protected function partyError(?object $party, array $data): ?string
    {
        return match (true) {
            filled($data['customer_id'] ?? null) => parent::partyError($party, $data),
            blank($data['new_customer_name'] ?? null) => __('Choose a customer, or type the name of someone who isn\'t one yet.'),
            default => null,
        };
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        $errors = $this->referralErrors($data, null);
        if (($data['valid_for'] ?? null) === 'On a date' && blank($data['valid_till'] ?? null)) {
            $errors['valid_till'] = __('Choose the last day of the offer.');
        } elseif (filled($data['valid_till'] ?? null) && Carbon::parse($data['valid_till'])->toDateString() < Carbon::parse($data['posting_date'])->toDateString()) {
            $errors['valid_till'] = __('The offer must end after its date.');
        }

        return $errors;
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, $company): array
    {
        return $this->freeQuantityErrors($i, $n, $item, $row);
    }

    public function onSubmit(Document $document): void
    {
        DB::table('quotations')->where('id', $document->getKey())->update(['status' => 'Open', 'refused_reason' => null]);
    }

    public function onCancel(Document $document): void
    {
        DB::table('quotations')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    /** An offer still waiting for an answer after its last day. */
    public static function expired(Document $quotation): bool
    {
        return $quotation->docstatus === DocStatus::Submitted && $quotation->status === 'Open'
            && $quotation->valid_till && Carbon::parse($quotation->valid_till)->toDateString() < now()->toDateString();
    }

    /** The steps its own design asks for in plain questions, so none has a button of its own beside them. */
    public function actions(): array
    {
        $may = fn (User $user, PermissionType $what, string $type = 'quotation') => app(Permissions::class)->can($user, DocType::named($type), $what);
        $is = fn (Document $d, string ...$status) => $d->docstatus === DocStatus::Submitted && in_array($d->status, $status, true);
        // Making the order or invoice says yes by itself; an offer that ended is renewed first.
        $agreed = fn (Document $d) => $is($d, 'Open', 'Said Yes') && ! self::expired($d);
        $action = fn (string $name, string $label, string $icon, callable $visible, callable $handler, string $success, array $form = []) => new DocumentAction($name, $label, $icon, $visible(...), $handler(...), $success, $form, hidden: true);

        return [
            $action('saidYes', __('Yes, they agree'), 'heroicon-o-check',
                fn (Document $d, User $u) => $is($d, 'Open', 'Said No') && ! self::expired($d) && $may($u, PermissionType::Write),
                fn (Document $d, User $u, array $data) => $this->agree($d, $u, $data['phone'] ?? null),
                __('The customer said yes. Make the order or the invoice next.'), [Input::text('phone', __('Their phone'))->maxLength(40)]),
            $action('saidNo', __('No, they refused'), 'heroicon-o-x-mark',
                fn (Document $d, User $u) => $is($d, 'Open', 'Said Yes') && $may($u, PermissionType::Write),
                fn (Document $d, User $u, array $data) => $this->answered($d, $u, 'Said No', $this->reason($data['reason'] ?? null)),
                __('The quotation is closed.'), [Input::select('reason', __('Why did they refuse?'), array_combine(self::REASONS, array_map(fn ($r) => __($r), self::REASONS)))]),
            $action('changedTheirMind', __('They changed their mind'), 'heroicon-o-arrow-path',
                fn (Document $d, User $u) => $is($d, 'Said No') && $may($u, PermissionType::Write),
                fn (Document $d, User $u) => $this->answered($d, $u, 'Open'),
                __('The quotation waits for the customer again.')),
            $action('giveMoreDays', __('Give 7 more days'), 'heroicon-o-clock',
                fn (Document $d, User $u) => self::expired($d) && $may($u, PermissionType::Write),
                fn (Document $d, User $u) => $this->write($d, $u, ['valid_for' => 'On a date', 'valid_till' => now()->addDays(self::MORE_DAYS)->toDateString()]),
                __('The offer is good for 7 more days.')),
            $action('changeOffer', __('Change the offer'), 'heroicon-o-pencil-square',
                fn (Document $d, User $u) => $is($d, 'Open', 'Said Yes', 'Said No') && $may($u, PermissionType::Cancel) && $may($u, PermissionType::Create),
                fn (Document $d, User $u) => $this->again($d, $u),
                __('Change what you need, then save and submit it again. The old offer is kept, marked as cancelled.')),
            $action('useTodaysPrices', __('Use today\'s prices'), 'heroicon-o-tag',
                fn (Document $d, User $u) => self::expired($d) && $may($u, PermissionType::Cancel) && $may($u, PermissionType::Create),
                fn (Document $d, User $u) => $this->atTodaysPrices($this->again($d, $u), $u),
                __('The offer starts today, at today\'s prices. Check it, then submit it.')),
            $action('makeSalesOrder', __('Make a sales order'), 'heroicon-o-clipboard-document-check',
                fn (Document $d, User $u) => $agreed($d) && $may($u, PermissionType::Create, 'sales_order'),
                fn (Document $d, User $u) => app(SellingChain::class)->make($this->agree($d, $u), 'sales_order', $u, fn ($r) => (string) $r->qty),
                __('Sales order created as a draft.')),
            $action('makeInvoice', __('Make the invoice'), 'heroicon-o-document-currency-dollar',
                fn (Document $d, User $u) => $agreed($d) && $may($u, PermissionType::Create, 'sales_invoice'),
                fn (Document $d, User $u, array $data) => $this->invoice($d, $u, $data['warehouse'] ?? null),
                __('Invoice created as a draft.'), [Input::text('warehouse', __('Goods leave from'))->maxLength(20)]),
        ];
    }

    /** The invoice for all of it. No order or delivery note will take the goods from stock, so the invoice does, and must know where from. */
    private function invoice(Document $quotation, User $user, mixed $warehouse): Document
    {
        $choices = $this->warehousesToAsk($quotation, $user);
        $ids = array_column($choices, 'id');
        if ($choices !== [] && ! in_array((int) $warehouse, $ids, true)) {
            if (count($ids) > 1) {
                throw ValidationException::withMessages(['data.warehouse' => __('Choose the warehouse the goods leave from.')]);
            }
            $warehouse = $ids[0];
        }

        return app(SellingChain::class)->make($this->agree($quotation, $user), 'sales_invoice', $user, fn ($r) => (string) $r->qty,
            ['update_stock' => true] + ($choices === [] ? [] : ['set_warehouse_id' => (int) $warehouse]));
    }

    /**
     * The warehouses an invoice of this offer can take the goods from, this user's usual one first; none when it isn't
     * asked: the territory or every item says where they are.
     *
     * @return list<array{id: int, name: string}>
     */
    public function warehousesToAsk(Document $quotation, User $user): array
    {
        $company = SellingChain::company($quotation);
        if (PartyAccounts::territory((int) $company->id, $quotation->territory_id ? (int) $quotation->territory_id : null)?->warehouse_id) {
            return [];
        }
        $items = DB::table('quotation_items')->where(['parent_type' => 'quotation', 'parent_id' => $quotation->getKey()])->pluck('item_id')->unique();
        $known = DB::table('item_defaults')->where(['parent_type' => 'item', 'company_id' => $company->id])->whereIn('parent_id', $items)->whereNotNull('default_warehouse_id')->pluck('parent_id')->all();
        $stocked = DB::table('items')->whereIn('id', $items)->pluck('is_stock_item', 'id');
        if ($items->every(fn ($id) => in_array($id, $known) || (! $stocked[$id] && ! Bundles::is((int) $id)))) {
            return [];
        }
        $type = DocType::named('warehouse');
        $allowed = app(Permissions::class)->allowedIds($user, $type);
        $usual = (int) (app(FieldDefaults::class)->for(DocType::named('sales_invoice'), $user, $company)['set_warehouse_id'] ?? 0);
        $names = DataTranslations::map('warehouse', 'warehouse_name');

        return DB::table('warehouses')->where(['company_id' => $company->id, 'is_group' => false, 'is_damaged' => false, 'is_transit' => false, 'is_enabled' => true])
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))->orderBy('warehouse_name')->get(['id', 'warehouse_name'])
            ->map(fn ($w) => ['id' => (int) $w->id, 'name' => $names[(int) $w->id] ?? $w->warehouse_name])->sortBy(fn (array $w) => $w['id'] === $usual ? 0 : 1)->values()->all();
    }

    /** They say yes: someone new becomes a customer now. */
    private function agree(Document $quotation, User $user, mixed $phone = null): Document
    {
        $customer = [];
        if (! $quotation->customer_id) {
            $phone = filled($phone) && is_string($phone) ? $phone : $quotation->new_customer_phone;
            if (blank($phone)) {
                throw ValidationException::withMessages(['data.phone' => __('Type their phone number first. Every customer has one.')]);
            }
            try {
                $new = app(NewCustomers::class)->create((string) $quotation->new_customer_name, $phone, true, 'C-'.$quotation->name, $user);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['data.phone' => collect($e->errors())->flatten()->first()]);
            }
            $customer = ['customer_id' => $new->getKey(), 'territory_id' => $new->territory_id, 'new_customer_name' => null, 'new_customer_phone' => null];
        }

        return $quotation->status === 'Said Yes' && ! $customer ? $quotation : $this->answered($quotation, $user, 'Said Yes', null, $customer);
    }

    private function answered(Document $quotation, User $user, string $status, ?string $reason = null, array $more = []): Document
    {
        return $this->write($quotation, $user, ['status' => $status, 'refused_reason' => $reason] + $more);
    }

    /** A submitted offer's items and prices never change; its answer and last day do, and its history says who changed them. */
    private function write(Document $quotation, User $user, array $values): Document
    {
        // Two people answering at once: the second one finds it answered.
        $now = DB::table('quotations')->where('id', $quotation->getKey())->lockForUpdate()->first(['status', 'docstatus']);
        if ((int) $now->docstatus !== 1 || $now->status !== $quotation->status) {
            throw ValidationException::withMessages(['status' => __('Someone else has just changed this quotation. Open it again to see it as it is now.')]);
        }
        $before = $quotation->attributesToArray();
        DB::table('quotations')->where('id', $quotation->getKey())->update($values + ['updated_at' => now()]);
        $quotation->refresh();
        $audit = app(AuditTrail::class);
        if ($changes = $audit->diff($quotation->docType(), $before, $quotation->attributesToArray())) {
            $audit->record($quotation, Activity::Updated, $user, $changes);
        }

        return $quotation;
    }

    private function reason(mixed $reason): ?string
    {
        if (blank($reason)) {
            return null;
        }
        if (! in_array($reason, self::REASONS, true)) {
            throw ValidationException::withMessages(['data.reason' => __('Choose one of the reasons, or leave it at "Not said".')]);
        }

        return $reason;
    }

    /** A new draft of the offer; the old one is kept as cancelled. */
    private function again(Document $quotation, User $user): Document
    {
        $documents = app(DocumentService::class);
        $draft = $documents->amend($documents->cancel($quotation, $user), $user);
        DB::table('quotations')->where('id', $draft->getKey())->update(['status' => 'Draft', 'refused_reason' => null]);

        return $draft->refresh();
    }

    /** The same offer from today: as many days, and the price list's prices of now with the discounts given. */
    private function atTodaysPrices(Document $draft, User $user): Document
    {
        $documents = app(DocumentService::class);
        $today = now()->toDateString();
        $days = $draft->valid_till ? max(1, (int) Carbon::parse($draft->posting_date)->startOfDay()->diffInDays(Carbon::parse($draft->valid_till)->startOfDay())) : null;
        $rows = $documents->rows($draft, 'items')->map->attributesToArray()->reject(fn (array $row) => ! empty($row['is_given_free']))->map(function (array $row) use ($draft, $today) {
            if (PricingRules::fromRule($row)) {
                $row['discount_percentage'] = null; // the rule gives it again, if it still applies
            }
            $listed = $row['price_list_rate'] !== null && $draft->price_list_id && app(PriceLookup::class)->rate((int) $row['item_id'], (int) $draft->price_list_id, (int) $row['uom_id'], $today);

            return ($listed ? ['rate' => null] : []) + $row;
        })->values()->all();

        return $documents->update($draft, ['posting_date' => $today, 'items' => $rows] + (in_array($draft->valid_for, [null, 'On a date'], true)
            ? ['valid_till' => $days ? now()->addDays($days)->toDateString() : null] : []), $user);
    }

    /** Its own design in the React screens (Aga, 2027-01-02). */
    public function screen(): ?string
    {
        return 'quotation';
    }

    public function screenProps(User $user, ?Document $document): array
    {
        return app(QuotationScreen::class)->props($user, $document);
    }

    public function screenInfo(array $data, User $user, ?Document $document = null): array
    {
        return app(QuotationScreen::class)->info($data, $user, $document);
    }

    public function personalForm(): array
    {
        return QuotationScreen::options();
    }

    public function alwaysShown(): array
    {
        return ['customer_id', 'new_customer_name', 'new_customer_phone', 'currency_id', 'conversion_rate', 'valid_for', 'valid_till', 'approval_pin'];
    }
}
