<?php

namespace App\Http\Controllers\Next;

use App\Models\User;
use App\Notices\Notice;
use App\Pos\HeldSale;
use App\Pos\HeldSales;
use App\Reports\Pos\PosReviewReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Offline sales to review (spec §6.4: never lost): sales a till made offline
 * that couldn't be recorded when it came back online. Managers who approve.
 */
final class PosHoldsController
{
    public function index(Request $request): Response
    {
        $this->user($request);

        return Inertia::render('PosHolds', [
            'sales' => HeldSale::query()->whereNull('resolved_at')->orderBy('sold_at')->get()->map(fn (HeldSale $s) => [
                'id' => $s->id,
                'soldAt' => $s->sold_at?->format('Y-m-d H:i'),
                'shift' => HeldSales::shift($s),
                'what' => HeldSales::describe($s),
                'cash' => HeldSales::cash($s),
                'error' => $s->error,
                'retryUrl' => "/next/pos-held-sales/{$s->id}/retry",
                'resolveUrl' => "/next/pos-held-sales/{$s->id}/resolve",
            ])->all(),
            'reviewUrl' => '/next/reports/'.PosReviewReport::key(),
        ]);
    }

    public function retry(Request $request, string $subdomain, int $id): RedirectResponse
    {
        $this->user($request);
        HeldSales::retry($this->open($id))->send();

        return back();
    }

    public function resolve(Request $request, string $subdomain, int $id): RedirectResponse
    {
        HeldSales::resolve($this->open($id), $this->user($request));
        Notice::success(__('Marked resolved.'))->send();

        return back();
    }

    private function open(int $id): HeldSale
    {
        return HeldSale::query()->whereNull('resolved_at')->findOrFail($id);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless(HeldSales::canReview($user), 403, __('Only managers who approve sales review offline sales. Ask an administrator.'));

        return $user;
    }
}
