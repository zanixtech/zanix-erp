<?php

namespace App\Http\Controllers\Next\Owner;

use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Frontend\Area;
use App\Frontend\Paged;
use App\Models\SubscriptionPayment;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Owner portal → Payments (spec §8.4): customers' payments to Zanix, for the owner and finance. Recorded on the customer; a mistake is voided here. */
final class PaymentsController
{
    private const PER_PAGE = 25;

    public function __construct(private readonly Payments $payments) {}

    public function index(Request $request): Response
    {
        $this->allow();
        $search = trim($request->string('search')->toString());
        $voided = in_array($request->query('voided'), ['yes', 'no'], true) ? (string) $request->query('voided') : '';
        $gateways = $this->payments->gateways();

        $page = SubscriptionPayment::query()
            ->when($search !== '', fn ($q) => $q->where('tenant_name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->when($voided === 'yes', fn ($q) => $q->whereNotNull('voided_at'))
            ->when($voided === 'no', fn ($q) => $q->whereNull('voided_at'))
            ->orderByDesc('received_on')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('Owner/Payments', [
            'search' => $search,
            'voided' => $voided,
            'payments' => Paged::of($page, fn (SubscriptionPayment $p) => [
                'id' => $p->id,
                'received' => $p->received_on?->toDateString(),
                'customer' => $p->tenant_name,
                'amount' => '$'.number_format((float) $p->amount, 2),
                'paidBy' => isset($gateways[$p->gateway]) ? $gateways[$p->gateway]->label() : $p->gateway,
                'paysFor' => $p->covers_from?->toDateString().' – '.$p->covers_until?->toDateString(),
                'receipt' => $p->reference,
                'recordedBy' => $p->recorded_by,
                'voidedOn' => $p->voided_at?->format('Y-m-d'),
                'voidReason' => $p->void_reason,
            ]),
            'url' => Area::Owner->url('payments'),
        ]);
    }

    /** Voids a payment entered by mistake: it stays listed, and its months come off the customer's paid period. */
    public function void(Request $request, int $id): RedirectResponse
    {
        $this->allow();
        $payment = SubscriptionPayment::query()->find($id)
            ?? abort(404, __('This payment no longer exists. Open the payment list again.'));
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => __('Why')]);

        try {
            $this->payments->void($payment, $data['reason'], $request->user('owner')?->name);
            Notice::success(__('Voided.'))->send();
        } catch (ValidationException $e) {
            Notice::danger((string) collect($e->errors())->flatten()->first())->send();
        }

        return back();
    }

    private function allow(): void
    {
        abort_unless((bool) OwnerRole::current()?->seesMoney(), 403, __('Only the owner and finance staff can see payments. Ask the owner if you need them.'));
    }
}
