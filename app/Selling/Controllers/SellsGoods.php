<?php

namespace App\Selling\Controllers;

use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\Inventory\Bundles;
use App\Metadata\DataTranslations;
use App\Metadata\DocumentService;
use App\Metadata\FieldDefaults;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Selling\PartyAccounts;
use App\Selling\Referrals;
use App\Selling\SellingChain;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the sales documents with a design of their own share on top of TransactionController (Aga, 2027-01-02):
 * goods given free on a line, a referral code, the customer's sales person, and a manager's approval that holds
 * only for what the manager saw.
 */
trait SellsGoods
{
    protected function kind(): string
    {
        return 'sales';
    }

    protected function partyField(): string
    {
        return 'customer_id';
    }

    protected function partyType(): string
    {
        return 'customer';
    }

    /** The customer's salesperson, unless the document says otherwise. */
    protected function withSalesPerson(array $data): array
    {
        if (blank($data['sales_person_id'] ?? null) && filled($data['customer_id'] ?? null)) {
            $data['sales_person_id'] = DB::table('customers')->where('id', $data['customer_id'])->value('sales_person_id');
        }

        return $data;
    }

    /**
     * An approval is for the document the manager saw: change what it was given for and it is asked again.
     *
     * @param  bool  $approving  a manager's PIN came with this save
     */
    protected function keepApproval(array $data, bool $approving): array
    {
        $seen = self::approvalKey($data);
        if ($approving) {
            $data['approved_for'] = $seen;
        } elseif (filled($data['approved_by_id'] ?? null) && filled($data['approved_for'] ?? null) && $data['approved_for'] !== $seen) {
            $data['approved_by_id'] = $data['approved_by'] = $data['approved_for'] = null;
        }

        return $data;
    }

    /** What a manager's approval was given for: who buys, what at which price, and what stays owed. */
    public static function approvalKey(array $data): string
    {
        $number = fn (mixed $v) => Decimal::is($v) ? bcadd((string) $v, '0', 9) : '0.000000000';
        $lines = collect($data['items'] ?? [])->where(fn ($row) => empty($row['is_free_item']))->map(fn ($row) => [
            (int) ($row['item_id'] ?? 0), (int) ($row['uom_id'] ?? 0), $number($row['qty'] ?? null), $number($row['rate'] ?? null),
            (int) (($row['free_uom_id'] ?? null) ?: ($row['uom_id'] ?? 0)), $number($row['free_qty'] ?? null),
        ])->values()->all();
        $now = filled($data['paid_now_method_id'] ?? null) ? (filled($data['paid_now_amount'] ?? null) ? $number($data['paid_now_amount']) : 'all') : 'none';

        return hash('sha256', (string) json_encode([(int) ($data['customer_id'] ?? 0), (int) ($data['currency_id'] ?? 0), $lines,
            $number($data['discount_amount'] ?? null), $number($data['referral_discount'] ?? null), $number($data['base_grand_total'] ?? null), $now]));
    }

    /** A line's free quantity is a line of its own, made again on every save. */
    protected function withGivenFree(array $rows): array
    {
        $rows = array_values(array_filter($rows, fn ($row) => empty($row['is_given_free'])));
        $free = [];
        foreach ($rows as $row) {
            if (empty($row['is_free_item']) && filled($row['item_id'] ?? null) && Decimal::is($row['free_qty'] ?? null) && bccomp((string) $row['free_qty'], '0', 6) > 0) {
                $free[] = ['item_id' => $row['item_id'], 'qty' => $row['free_qty'], 'uom_id' => ($row['free_uom_id'] ?? null) ?: ($row['uom_id'] ?? null), 'rate' => '0',
                    'is_free_item' => true, 'is_given_free' => true, 'warehouse_id' => $row['warehouse_id'] ?? null, 'batch_id' => $row['batch_id'] ?? null, 'cost_center_id' => $row['cost_center_id'] ?? null];
            }
        }

        return [...$rows, ...$free];
    }

    /** A mistake on a line made from a free quantity is shown on the line the quantity was typed on. */
    protected function validateAsTyped(array $data, ?Document $existing): void
    {
        try {
            parent::validate($data, $existing);
        } catch (ValidationException $e) {
            $rows = array_values($data['items'] ?? []);
            $typed = array_keys(array_filter($rows, fn ($row) => empty($row['is_free_item']) && Decimal::is($row['free_qty'] ?? null) && bccomp((string) $row['free_qty'], '0', 6) > 0));
            $made = array_keys(array_filter($rows, fn ($row) => ! empty($row['is_given_free'])));
            $from = count($typed) === count($made) ? array_combine($made, $typed) : [];
            $errors = [];
            foreach ($e->errors() as $key => $messages) {
                if (preg_match('/^items\.(\d+)\.(.+)$/', $key, $m) && isset($from[(int) $m[1]])) {
                    $line = $from[(int) $m[1]];
                    $messages = array_map(fn ($text) => str_replace(__('Row :n', ['n' => (int) $m[1] + 1]).':', __('Row :n', ['n' => $line + 1]).':', $text), $messages);
                    $key = "items.{$line}.".(in_array($m[2], ['qty', 'uom_id', 'serial_nos'], true) ? 'free_qty' : $m[2]);
                }
                $errors[$key] ??= $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }

    /** What is wrong with the free quantity typed on a line. */
    protected function freeQuantityErrors(int $i, int $n, object $item, array $row): array
    {
        if (! empty($row['is_given_free']) || blank($row['free_qty'] ?? null)) {
            return [];
        }
        if (! Decimal::is($row['free_qty']) || bccomp((string) $row['free_qty'], '0', 6) < 0) {
            return ["items.{$i}.free_qty" => __('Row :n: the free quantity can\'t be less than 0.', ['n' => $n])];
        }

        return $item->has_serial_no && bccomp((string) $row['free_qty'], '0', 6) > 0
            ? ["items.{$i}.free_qty" => __('Row :n: :item is sold by serial number. To give one free, add it on a line of its own with a 100% discount, and its serial number.', ['n' => $n, 'item' => $item->item_name])] : [];
    }

    /** A referral code's discount comes off the whole document, after every other discount (spec §6.3). */
    protected function documentDiscount(array $data, string $gross): array
    {
        [$data, $discount] = parent::documentDiscount($data, $gross);
        $referral = app(Referrals::class)->find($data['referral_code'] ?? null, (int) ($data['company_id'] ?? 0));
        $data['referral_code'] = filled($data['referral_code'] ?? null) ? trim((string) $data['referral_code']) : null;
        $data['referral_code_id'] = $referral?->id;
        $data['referral_discount'] = app(Referrals::class)->discount($referral, bcsub($gross, $discount, 3), (string) ($data['conversion_rate'] ?? '1'));

        return [$data, bcadd($discount, $data['referral_discount'], 3)];
    }

    /**
     * The warehouse for the next document, asked only when nothing else says it.
     *
     * @return array<string, int> its set_warehouse_id, or nothing
     */
    protected function leavesFrom(Document $document, User $user, mixed $warehouse): array
    {
        $ids = array_column($this->warehousesToAsk($document, $user), 'id');
        if ($ids === []) {
            return [];
        }
        if (! in_array((int) $warehouse, $ids, true)) {
            if (count($ids) > 1) {
                throw ValidationException::withMessages(['data.warehouse' => __('Choose the warehouse the goods leave from.')]);
            }
            $warehouse = $ids[0];
        }

        return ['set_warehouse_id' => (int) $warehouse];
    }

    /**
     * The warehouses the next step of this document can take the goods from, this user's usual one first; none when it isn't
     * asked: its own warehouse, the territory or every item says where they are.
     *
     * @return list<array{id: int, name: string}>
     */
    public function warehousesToAsk(Document $document, User $user): array
    {
        $company = SellingChain::company($document);
        if (PartyAccounts::territory((int) $company->id, $document->territory_id ? (int) $document->territory_id : null)?->warehouse_id) {
            return [];
        }
        $items = app(DocumentService::class)->rows($document, 'items')->filter(fn ($r) => blank($r->getAttribute('warehouse_id')))->pluck('item_id')->unique();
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

    /** Changes what may still change on a submitted document, and its history says who changed it. */
    protected function writeSubmitted(Document $document, User $user, array $values, string $changedMeanwhile): Document
    {
        $table = DB::table($document->getTable());
        // Two people answering at once: the second one finds it answered.
        $now = (clone $table)->where('id', $document->getKey())->lockForUpdate()->first(['status', 'docstatus']);
        if ((int) $now->docstatus !== 1 || $now->status !== $document->status) {
            throw ValidationException::withMessages(['status' => $changedMeanwhile]);
        }
        $before = $document->attributesToArray();
        (clone $table)->where('id', $document->getKey())->update($values + ['updated_at' => now()]);
        $document->refresh();
        $audit = app(AuditTrail::class);
        if ($changes = $audit->diff($document->docType(), $before, $document->attributesToArray())) {
            $audit->record($document, Activity::Updated, $user, $changes);
        }

        return $document;
    }

    /** @param  int|null  $invoiceId  the invoice itself, whose own use of the code doesn't count */
    protected function referralErrors(array $data, ?int $invoiceId): array
    {
        $referrals = app(Referrals::class);
        $error = blank($data['referral_code'] ?? null) ? null : $referrals->error((string) $data['referral_code'],
            $referrals->find($data['referral_code'], (int) $data['company_id']), Carbon::parse($data['posting_date'])->toDateString(), $invoiceId);

        return $error ? ['referral_code' => $error] : [];
    }
}
