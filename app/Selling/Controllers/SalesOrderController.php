<?php

namespace App\Selling\Controllers;

use App\Forms\Input;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\Deposits;
use App\Selling\OrderProgress;
use App\Selling\SalesOrderScreen;
use App\Selling\SellingChain;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales Order (spec §6.3): what the customer ordered and when they want it; delivery notes and invoices are made from
 * it, and it shows how much is delivered and invoiced. It posts nothing itself: a deposit is a Payment of its own.
 */
class SalesOrderController extends TransactionController
{
    use SellsGoods;

    /** When the customer wants the goods. */
    public const DELIVER_IN = ['Tomorrow', 'In 3 days', 'In 7 days', 'On a date'];

    /** What a new order starts with. */
    public const USUAL = 'In 3 days';

    private const DAYS = ['Tomorrow' => 1, 'In 3 days' => 3, 'In 7 days' => 7];

    /** Why the rest of an order isn't wanted. */
    public const REASONS = ['They do not want the rest', 'We cannot get the goods', 'They found a better price'];

    public function prepare(array $data): array
    {
        $approving = filled($data['approval_pin'] ?? null);
        $data = $this->withSalesPerson($this->prepareLines($this->deliverBy($data)));
        foreach ($data['items'] ?? [] as $i => $row) {
            $data['items'][$i]['warehouse_id'] = ($row['warehouse_id'] ?? null) ?: ($data['set_warehouse_id'] ?? null);
        }

        return $this->keepApproval($data, $approving);
    }

    /** "In 3 days" follows the order's date; a day given alone is a date of its own. */
    private function deliverBy(array $data): array
    {
        if (blank($data['deliver_in'] ?? null)) {
            $data['deliver_in'] = filled($data['delivery_date'] ?? null) ? 'On a date' : null;
        }
        if ($days = self::DAYS[$data['deliver_in'] ?? ''] ?? null) {
            $data['delivery_date'] = Carbon::parse($data['posting_date'] ?? now())->addDays($days)->toDateString();
        }

        return $data;
    }

    public function newValues(): array
    {
        return ['deliver_in' => self::USUAL];
    }

    public function validate(array $data, ?Document $existing): void
    {
        $this->validateAsTyped($data, $existing);
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, $company): array
    {
        return $this->freeQuantityErrors($i, $n, $item, $row);
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        $errors = $this->referralErrors($data, null) + SellingChain::linkErrors($data, ['quotation_detail_id' => ['quotation_items', 'quotations']]);
        if (($data['deliver_in'] ?? null) === 'On a date' && blank($data['delivery_date'] ?? null)) {
            $errors['delivery_date'] = __('Choose the day the customer wants the goods.');
        } elseif (filled($data['delivery_date'] ?? null) && Carbon::parse($data['delivery_date'])->toDateString() < Carbon::parse($data['posting_date'])->toDateString()) {
            $errors['delivery_date'] = __('The delivery date can\'t be before the order date.');
        }

        return $errors + $this->depositErrors($data);
    }

    private function depositErrors(array $data): array
    {
        $amount = $data['paid_now_amount'] ?? null;
        if (blank($data['paid_now_method_id'] ?? null)) {
            return filled($amount) ? ['paid_now_method_id' => __('Choose how the deposit was paid.')] : [];
        }
        if ($wrong = Deposits::methodError((int) $data['paid_now_method_id'], (int) $data['company_id'], (int) $data['currency_id'])) {
            return ['paid_now_method_id' => $wrong];
        }

        return match (true) {
            ! Decimal::is($amount) || bccomp((string) $amount, '0', 3) <= 0 => ['paid_now_amount' => __('Type the deposit, or choose "No".')],
            bccomp((string) $amount, (string) ($data['grand_total'] ?? '0'), 3) > 0 => ['paid_now_amount' => __('The deposit is more than the order.')],
            default => [],
        };
    }

    public function onSubmit(Document $document): void
    {
        DB::table('sales_orders')->where('id', $document->getKey())->update(['status' => 'To Deliver and Bill', 'closed_reason' => null, 'closed_deposit' => null]);
        app(SellingChain::class)->refresh('sales_order', $document->getKey());
        $this->quotations($document);
        app(Deposits::class)->receive($document);
    }

    public function beforeCancel(Document $document): void
    {
        if (($after = $this->madeFrom((int) $document->getKey()))->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('This order was already delivered or billed (:names). Cancel those first.', ['names' => $after->join(', ')])]);
        }
        // Credit is the customer's to use anywhere: what it paid would be owed again without anyone noticing.
        $deposit = app(Deposits::class)->of((int) $document->getKey());
        $used = $deposit ? app(Deposits::class)->usedOn((int) $deposit->id)->pluck('name')->unique() : collect();
        if ($used->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('The deposit of this order was already used on :names. Close the order instead, or cancel those first.', ['names' => $used->join(', ')])]);
        }
    }

    /** The submitted deliveries and invoices of an order. */
    private function madeFrom(int $id)
    {
        $rows = DB::table('sales_order_items')->where(['parent_type' => 'sales_order', 'parent_id' => $id])->pluck('id');

        return DB::table('delivery_note_items')->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.parent_id')->whereIn('so_detail_id', $rows)->where('delivery_notes.docstatus', 1)->pluck('delivery_notes.name')
            ->merge(DB::table('sales_invoice_items')->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.parent_id')->whereIn('so_detail_id', $rows)->where('sales_invoices.docstatus', 1)->pluck('sales_invoices.name'))->unique();
    }

    public function onCancel(Document $document): void
    {
        app(Deposits::class)->cancel($document);
        DB::table('sales_orders')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
        $this->quotations($document);
    }

    private function quotations(Document $order): void
    {
        $lines = DB::table('sales_order_items')->where(['parent_type' => 'sales_order', 'parent_id' => $order->getKey()])->whereNotNull('quotation_detail_id')->pluck('quotation_detail_id');
        DB::table('quotation_items')->whereIn('id', $lines)->distinct()->pluck('parent_id')->each(fn ($id) => app(SellingChain::class)->refresh('quotation', (int) $id));
    }

    /** The steps its own design offers beside what it says about the order. */
    public function actions(): array
    {
        $may = fn (User $user, PermissionType $what, string $type = 'sales_order') => app(Permissions::class)->can($user, DocType::named($type), $what);
        $open = fn (Document $d) => $d->docstatus === DocStatus::Submitted && ! in_array($d->status, ['Completed', 'Closed'], true);
        $from = [Input::text('warehouse', __('Goods leave from'))->maxLength(20)];
        $progress = fn (Document $d) => OrderProgress::of((int) $d->getKey());
        $action = fn (string $name, string $label, string $icon, callable $visible, callable $handler, string $success, array $form = []) => new DocumentAction($name, $label, $icon, $visible(...), $handler(...), $success, $form, hidden: true);

        return [
            $action('makeDeliveryNote', __('Make Delivery Note'), 'heroicon-o-truck',
                fn (Document $d, User $u) => $open($d) && in_array($d->status, ['To Deliver and Bill', 'To Deliver'], true) && $may($u, PermissionType::Create, 'delivery_note'),
                fn (Document $d, User $u, array $data) => app(SellingChain::class)->make($d, 'delivery_note', $u, fn ($r) => SellingChain::left($r, 'delivered_qty'), $this->leavesFrom($d, $u, $data['warehouse'] ?? null)),
                __('Delivery note created as a draft.'), $from),
            $action('makeInvoice', __('Make the invoice'), 'heroicon-o-document-currency-dollar',
                fn (Document $d, User $u) => $open($d) && $may($u, PermissionType::Create, 'sales_invoice') && $progress($d)->any(OrderProgress::ahead(...)),
                function (Document $d, User $u, array $data) use ($progress) {
                    $ahead = $progress($d)->rows->mapWithKeys(fn ($r) => [(int) $r->id => OrderProgress::ahead($r)]);

                    $delivers = ! SellingChain::company($d)->uses_delivery_notes;

                    return app(SellingChain::class)->make($d, 'sales_invoice', $u, fn ($r) => $ahead[(int) $r->getKey()] ?? '0', ['update_stock' => $delivers] + ($delivers ? $this->leavesFrom($d, $u, $data['warehouse'] ?? null) : []));
                },
                __('Invoice created as a draft.'), $from),
            $action('invoiceDelivered', __('Invoice what was delivered'), 'heroicon-o-document-currency-dollar',
                fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && $may($u, PermissionType::Create, 'sales_invoice') && $progress($d)->any(OrderProgress::toInvoice(...)),
                fn (Document $d, User $u) => app(SellingChain::class)->invoiceDelivered($d, $u, services: $d->status !== 'Closed'),
                __('Invoice created as a draft.')),
            $action('changeOrder', __('Change the order'), 'heroicon-o-pencil-square',
                fn (Document $d, User $u) => $open($d) && $may($u, PermissionType::Cancel) && $may($u, PermissionType::Create) && $this->madeFrom((int) $d->getKey())->isEmpty(),
                fn (Document $d, User $u) => $this->again($d, $u),
                __('Change what you need, then save and submit it again. The old order is kept, marked as cancelled.')),
            $action('closeOrder', __('Close the order'), 'heroicon-o-archive-box-x-mark',
                fn (Document $d, User $u) => $open($d) && $may($u, PermissionType::Write) && $progress($d)->any(OrderProgress::ahead(...)),
                fn (Document $d, User $u, array $data) => $this->close($d, $u, $data),
                __('The order is closed.'), [
                    Input::select('reason', __('Why?'), array_combine(self::REASONS, array_map(fn ($r) => __($r), self::REASONS))),
                    Input::select('deposit', __('What happens to the deposit?'), [Deposits::USE => __('Use it on the invoice'), Deposits::KEEP => __('Keep it as credit'), Deposits::BACK => __('Give it back')]),
                    Input::text('method', __('Pay it from'))->maxLength(20),
                    Input::text('pin', __('Manager PIN'))->maxLength(20),
                ]),
            $action('openAgain', __('Open it again'), 'heroicon-o-arrow-path',
                fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && $d->status === 'Closed' && $may($u, PermissionType::Write),
                fn (Document $d, User $u) => $this->open($d, $u),
                __('The order is open again.')),
        ];
    }

    /** The rest isn't wanted: nothing more is delivered, what was delivered stays and can still be invoiced. */
    private function close(Document $order, User $user, array $data): Document
    {
        $reason = $data['reason'] ?? null;
        if (filled($reason) && ! in_array($reason, self::REASONS, true)) {
            throw ValidationException::withMessages(['data.reason' => __('Choose one of the reasons, or leave it at "Not said".')]);
        }
        $payment = app(Deposits::class)->of((int) $order->getKey(), lock: true);
        $choice = null;
        if ($payment && bccomp(Deposits::left($payment), '0', 3) > 0) {
            $choice = $data['deposit'] ?? null;
            if (! in_array($choice, [Deposits::USE, Deposits::KEEP, Deposits::BACK], true)) {
                throw ValidationException::withMessages(['data.deposit' => __('Choose what happens to the deposit.')]);
            }
            if ($choice === Deposits::USE && ! OrderProgress::of((int) $order->getKey())->any(OrderProgress::toInvoice(...))) {
                throw ValidationException::withMessages(['data.deposit' => __('Nothing that was delivered is waiting for an invoice. Keep the deposit as credit, or give it back.')]);
            }
        }
        $order = $this->change($order, $user, ['status' => 'Closed', 'closed_reason' => filled($reason) ? $reason : null, 'closed_deposit' => $choice]);
        if ($choice === Deposits::BACK) {
            app(Deposits::class)->giveBack($order, (int) ($data['method'] ?? 0), $data['pin'] ?? null, $user);
        }

        return $order;
    }

    private function open(Document $order, User $user): Document
    {
        $order = $this->change($order, $user, ['status' => 'To Deliver and Bill', 'closed_reason' => null, 'closed_deposit' => null]);
        app(SellingChain::class)->refresh('sales_order', (int) $order->getKey());

        return $order->refresh();
    }

    private function change(Document $order, User $user, array $values): Document
    {
        return $this->writeSubmitted($order, $user, $values, __('Someone else has just changed this order. Open it again to see it as it is now.'));
    }

    /** A new draft of the order; the old one is kept as cancelled, its deposit with it: submitting the new one records it again. */
    private function again(Document $order, User $user): Document
    {
        $documents = app(DocumentService::class);
        $draft = $documents->amend($documents->cancel($order, $user), $user);
        DB::table('sales_orders')->where('id', $draft->getKey())->update(['status' => 'Draft', 'per_delivered' => 0, 'per_billed' => 0]);

        return $draft->refresh();
    }

    /** Its own design in the React screens (Aga, 2027-01-02). */
    public function screen(): ?string
    {
        return 'sales_order';
    }

    public function screenProps(User $user, ?Document $document): array
    {
        return app(SalesOrderScreen::class)->props($user, $document);
    }

    public function screenInfo(array $data, User $user, ?Document $document = null): array
    {
        return app(SalesOrderScreen::class)->info($data, $user, $document);
    }

    public function personalForm(): array
    {
        return SalesOrderScreen::options();
    }

    public function alwaysShown(): array
    {
        return ['customer_id', 'currency_id', 'conversion_rate', 'deliver_in', 'delivery_date', 'approval_pin'];
    }
}
