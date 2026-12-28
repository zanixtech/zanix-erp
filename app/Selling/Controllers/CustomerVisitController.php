<?php

namespace App\Selling\Controllers;

use App\Forms\Input;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Selling\Visits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer visits (Hunar, 2026-12-28). A rep checks in from the field app with
 * where they stand: it must be within the company's check-in distance of the
 * customer's saved location, and a customer with no location gets this one.
 * One visit is open per rep at a time; checking out records what came of it.
 * A failed visit (the rep was there but couldn't check in) is opened and
 * closed at once with its reason. Where they checked in is never changed.
 */
class CustomerVisitController extends DocumentController
{
    public const OUTCOMES = ['Order Placed', 'No Order', 'Debt Collected', 'Just Visit'];

    /** Kept as they were checked in: an edit never moves them. */
    private const FIXED = ['company_id', 'customer_id', 'rep', 'rep_id', 'checkin_at', 'checkin_lat', 'checkin_lng', 'distance', 'saved_location', 'is_failed'];

    public function __construct(private readonly DocumentService $documents) {}

    public function prepare(array $data): array
    {
        if (filled($data['id'] ?? null) && ($before = DB::table('customer_visits')->find($data['id']))) {
            foreach (self::FIXED as $field) {
                $data[$field] = $before->{$field};
            }
            // Checking out stamps the time itself; once out, it stays.
            $data['checkout_at'] = $before->checkout_at ?? (filled($data['checkout_at'] ?? null) ? now() : null);

            return $data;
        }

        $user = auth()->user();
        $data['rep_id'] = $user?->getKey();
        $data['rep'] = $user?->name;
        $data['checkin_at'] = now();
        $data['company_id'] = ($data['company_id'] ?? null) ?: $user?->currentCompany()?->id;
        $data['is_failed'] = filter_var($data['is_failed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $data['checkout_at'] = $data['is_failed'] ? now() : null;
        if ($data['is_failed']) {
            $data['outcome'] = 'No Order';
        }

        $customer = filled($data['customer_id'] ?? null) ? DB::table('customers')->find($data['customer_id']) : null;
        $here = $this->point($data);
        $data['distance'] = null;
        $data['saved_location'] = false;
        if ($customer && $here) {
            if ($customer->latitude !== null && $customer->longitude !== null) {
                $data['distance'] = round(Visits::metres((float) $customer->latitude, (float) $customer->longitude, $here[0], $here[1]), 1);
            } elseif (! $data['is_failed']) {
                $data['saved_location'] = true; // saved on the customer once the visit is
                $data['distance'] = 0;
            }
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        if ($existing) {
            if (filled($data['checkout_at'] ?? null) && blank($data['outcome'] ?? null)) {
                $errors['outcome'] = __('Choose what came of the visit to check out.');
            }
            if (($data['outcome'] ?? null) === 'No Order' && blank($data['reason'] ?? null) && filled($data['checkout_at'] ?? null)) {
                $errors['reason'] = __('Say why there was no order.');
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            return;
        }

        if (! $this->point($data)) {
            throw ValidationException::withMessages(['checkin_lat' => __('Your location is missing or not valid. Turn on location for the app and try again.')]);
        }
        $customer = DB::table('customers')->find($data['customer_id'] ?? null);
        if ($data['is_failed']) {
            if (blank($data['reason'] ?? null)) {
                throw ValidationException::withMessages(['reason' => __('Say why you couldn\'t check in, e.g. "The shop says I am too far; the saved location is wrong".')]);
            }

            return;
        }

        $open = DB::table('customer_visits')->join('customers', 'customers.id', '=', 'customer_visits.customer_id')
            ->where('customer_visits.rep_id', $data['rep_id'])->whereNull('customer_visits.checkout_at')->first(['customer_visits.name', 'customers.customer_name']);
        if ($open) {
            throw ValidationException::withMessages(['customer_id' => __('You are still checked in at :customer (:visit). Check out there first.', ['customer' => $open->customer_name, 'visit' => $open->name])]);
        }

        $limit = (int) (Company::query()->whereKey($data['company_id'])->value('visit_distance') ?? 50);
        if ($customer && $data['distance'] !== null && $data['distance'] > $limit) {
            throw ValidationException::withMessages(['distance' => __('You are :distance m from :customer\'s saved location; you must be within :limit m to check in. If you are at the customer, report a failed visit so the office can correct the location.', [
                'distance' => (string) (int) round((float) $data['distance']), 'customer' => $customer->customer_name, 'limit' => (string) $limit])]);
        }
    }

    public function afterSave(Document $document, bool $created): void
    {
        // A customer without a location gets the one this check-in was made at.
        if ($created && $document->saved_location) {
            DB::table('customers')->where('id', $document->customer_id)->whereNull('latitude')
                ->update(['latitude' => $document->checkin_lat, 'longitude' => $document->checkin_lng, 'updated_at' => now()]);
        }
    }

    public function actions(): array
    {
        return [new DocumentAction('checkOut', __('Check Out'), 'heroicon-o-arrow-right-start-on-rectangle',
            fn (Document $d, User $u) => $d->checkout_at === null && ($u->is_admin || (int) $d->rep_id === (int) $u->getKey()),
            fn (Document $d, User $u, array $data) => $this->checkOut($d, $u, $data),
            __('Checked out.'),
            form: [
                Input::select('outcome', __('Outcome'), array_combine(self::OUTCOMES, array_map(fn ($o) => __($o), self::OUTCOMES)))->required()->default('Order Placed'),
                Input::textarea('reason', __('Reason'), 2)->help(__('Required when there was no order.')),
            ], primary: true)];
    }

    /** "Check Out": what came of the visit (a reason when there was no order), stamped now. */
    public function checkOut(Document $visit, User $user, array $data): Document
    {
        $outcome = $data['outcome'] ?? null;
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw ValidationException::withMessages(['data.outcome' => __('Choose what came of the visit to check out.')]);
        }
        if ($outcome === 'No Order' && blank($data['reason'] ?? null)) {
            throw ValidationException::withMessages(['data.reason' => __('Say why there was no order.')]);
        }

        return $this->documents->update($visit, ['outcome' => $outcome, 'reason' => $data['reason'] ?? null, 'checkout_at' => 'now'], $user);
    }

    /** @return array{0: float, 1: float}|null where the rep checked in, when it is a real place */
    private function point(array $data): ?array
    {
        $lat = $data['checkin_lat'] ?? null;
        $lng = $data['checkin_lng'] ?? null;
        if (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180 || ((float) $lat === 0.0 && (float) $lng === 0.0)) {
            return null;
        }

        return [(float) $lat, (float) $lng];
    }
}
