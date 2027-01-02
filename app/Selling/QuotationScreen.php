<?php

namespace App\Selling;

use App\Metadata\DocStatus;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\Controllers\QuotationController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the quotation's own form design shows beside the document's fields (Aga, 2027-01-02): each line's stock, the
 * discounts added up, why a manager must approve, and where the offer stands. It reads only; every rule stays in
 * QuotationController.
 */
final class QuotationScreen
{
    public function __construct(private readonly Permissions $permissions, private readonly SalesInvoiceScreen $sales) {}

    /** What stays the same while the offer is typed. */
    public function props(User $user, ?Document $document): array
    {
        return array_intersect_key($this->sales->props($user, $document), ['currencies' => true, 'uses' => true]);
    }

    /** What follows the values on the form, as QuotationController::prepare left them. */
    public function info(array $data, User $user, ?Document $document): array
    {
        $shared = $this->sales->shared('quotation', $data, $user, $document, everywhere: true);

        $state = $document ? self::state($document) : 'draft';

        return $shared === [] ? [] : $shared + [
            'validTill' => filled($data['valid_till'] ?? null) ? Carbon::parse($data['valid_till'])->toDateString() : null,
            'state' => $state,
            // Asked beside "Make the invoice", when nothing says where the goods are.
            'warehouses' => in_array($state, ['waiting', 'yes'], true) ? app(QuotationController::class)->warehousesToAsk($document, $user) : [],
            'made' => $document && $document->docstatus === DocStatus::Submitted ? $this->made((int) $document->getKey(), $user) : [],
        ];
    }

    /** Where the offer stands: draft, waiting, expired, yes, no, done (ordered or invoiced) or cancelled. */
    public static function state(Document $quotation): string
    {
        return match (true) {
            $quotation->docstatus === DocStatus::Draft => 'draft',
            $quotation->docstatus === DocStatus::Cancelled => 'cancelled',
            $quotation->status === 'Ordered' => 'done',
            $quotation->status === 'Said Yes' => 'yes',
            $quotation->status === 'Said No' => 'no',
            QuotationController::expired($quotation) => 'expired',
            default => 'waiting',
        };
    }

    /**
     * The orders and invoices made from it, drafts too, so nobody makes the same one twice.
     *
     * @return list<array{type: string, name: string, url: string|null, draft: bool}>
     */
    private function made(int $id, User $user): array
    {
        $lines = DB::table('quotation_items')->where(['parent_type' => 'quotation', 'parent_id' => $id])->pluck('id');

        return collect(['sales_order' => 'sales_orders', 'sales_invoice' => 'sales_invoices'])->flatMap(fn (string $table, string $type) => DB::table($table)->where('docstatus', '<', 2)
            ->whereIn('id', DB::table($type.'_items')->select('parent_id')->where('parent_type', $type)->whereIn('quotation_detail_id', $lines))->orderBy('id')->get(['id', 'name', 'docstatus'])
            ->map(fn ($d) => ['type' => $type, 'name' => $d->name, 'draft' => (int) $d->docstatus === 0,
                'url' => $this->permissions->can($user, DocType::named($type), PermissionType::Read) ? "/next/d/{$type}/{$d->id}" : null]))->values()->all();
    }

    /** "My quotation form": what each switch shows, and what it can start as. */
    public static function options(): array
    {
        return [
            ['title' => __('Offer'), 'options' => [
                ['key' => 'valid', 'label' => __('How long is the offer good for?'), 'fields' => ['valid_for'], 'start' => 'valid_for', 'always' => true, 'simple' => true],
            ]],
            ['title' => __('Items and discounts'), 'options' => [
                ['key' => 'free', 'label' => __('Free quantity'), 'fields' => ['items.free_qty', 'items.free_uom_id'], 'simple' => true],
                ['key' => 'line_discount', 'label' => __('Discount in each row'), 'help' => __('Percent and amount'), 'fields' => ['items.discount_percentage', 'items.discount_amount'], 'simple' => true],
                ['key' => 'discount', 'label' => __('Discount on the whole quotation'), 'fields' => ['additional_discount_percentage', 'discount_amount'], 'simple' => true],
                ['key' => 'referral', 'label' => __('Referral code'), 'help' => __('Gives the discount by itself'), 'fields' => ['referral_code']],
            ]],
            ['title' => __('More options'), 'options' => [
                ['key' => 'price_list', 'label' => __('Price list'), 'fields' => ['price_list_id'], 'start' => 'price_list_id', 'simple' => true],
                ['key' => 'sales_person', 'label' => __('Sales person'), 'fields' => ['sales_person_id'], 'start' => 'sales_person_id', 'simple' => true],
                ['key' => 'territory', 'label' => __('Territory'), 'help' => __('Comes from the customer'), 'fields' => ['territory_id']],
                ['key' => 'note', 'label' => __('Note printed on the quotation'), 'fields' => ['remarks'], 'simple' => true],
            ]],
        ];
    }
}
