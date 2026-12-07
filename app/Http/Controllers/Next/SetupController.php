<?php

namespace App\Http\Controllers\Next;

use App\Frontend\ReactUrl;
use App\Frontend\ShellNotices;
use App\Models\Currency;
use App\Models\User;
use App\Notices\Notice;
use App\Setup\SampleData;
use App\Setup\SetupWizard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Setup (spec §5.1): the wizard a new customer finishes after signup, and
 * afterwards the place to delete the sample data. Administrators only.
 */
final class SetupController
{
    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $pending = SetupWizard::pending();

        return Inertia::render('Setup', [
            'pending' => $pending,
            'values' => $pending ? SetupWizard::defaults($user) : null,
            'currencies' => $pending ? Currency::query()->orderByDesc('is_enabled')->orderBy('code')->get()
                ->map(fn (Currency $c) => ['value' => (string) $c->id, 'label' => $c->code.' · '.$c->currency_name])->all() : [],
            'methods' => [['value' => 'FIFO', 'label' => __('FIFO: first in, first out')], ['value' => 'Moving Average', 'label' => __('Moving average')]],
            // This page is where the setup banner leads.
            'banners' => ShellNotices::banners($user, [ShellNotices::SETUP]),
            'finishUrl' => ReactUrl::to('setup', absolute: false),
            'ownersUrl' => ReactUrl::to('setup/owners', absolute: false),
            'sampleUrl' => ReactUrl::to('setup/sample-data', absolute: false),
        ]);
    }

    /** The owners step: their shares must add up to 100%. */
    public function checkOwners(Request $request): JsonResponse
    {
        $this->user($request);
        SetupWizard::checkShares(array_values((array) $request->input('owners', [])));

        return response()->json(['ok' => true]);
    }

    public function finish(Request $request, SetupWizard $wizard): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless(SetupWizard::pending(), 409, __('Setup is already finished.'));
        $data = $request->validate([
            'name' => ['nullable', 'string'], 'tax_id' => ['nullable', 'string'], 'taxes_enabled' => ['boolean'],
            'currency_id' => ['nullable', 'integer'], 'stock_valuation_method' => ['nullable', 'string'],
            'owners' => ['array'], 'owners.*.partner_name' => ['nullable', 'string'], 'owners.*.share_percent' => ['nullable', 'numeric'],
            'sample_data' => ['boolean'],
        ]);

        try {
            $wizard->finish($user, $data, array_values($data['owners'] ?? []), (bool) ($data['sample_data'] ?? false));
        } catch (ValidationException $e) {
            Notice::danger(__('Setup is not finished yet.'))->persistent()->body((string) collect($e->errors())->flatten()->first())->send();

            return back();
        }

        Notice::success(__('Your company is ready.'))->send();

        return redirect(ReactUrl::to('', absolute: false));
    }

    public function deleteSample(Request $request, SampleData $sample): RedirectResponse
    {
        $kept = $sample->deleteAndTell($this->user($request));

        return redirect(ReactUrl::to($kept ? 'setup' : '', absolute: false));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless(SetupWizard::canOpen($user), 403, __('Setup is finished and there is no sample data left to delete.'));

        return $user;
    }
}
