<?php

namespace App\Pos\Controllers;

use App\Metadata\DocStatus;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Document;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A cashier shift (spec §6.4). Saving it opens the shift with the money in
 * the drawer per payment method; submitting closes it with what was counted.
 * Expected = opening + money taken − money paid back through the shift's
 * payments; the difference is reported per method.
 */
class PosShiftController extends DocumentController
{
    public function __construct(private readonly DocumentService $documents) {}

    public function prepare(array $data): array
    {
        $profile = DB::table('pos_profiles')->find($data['pos_profile_id'] ?? null);
        $data['company_id'] = $profile?->company_id;
        if (blank($data['id'] ?? null)) {
            $user = auth()->user();
            $data['cashier_id'] = $user?->getKey();
            $data['cashier'] = $user?->name;
            $data['posting_date'] = now()->toDateString();
            $data['opened_at'] = now();
            $data['status'] = 'Open';
        }

        // One row per method the till takes: cash first, then the profile's others.
        $methods = $profile ? [(int) $profile->cash_method_id, ...DB::table('pos_profile_methods')->where(['parent_type' => 'pos_profile', 'parent_id' => $profile->id])->orderBy('idx')->pluck('payment_method_id')->map(fn ($id) => (int) $id)->all()] : [];
        $given = collect($data['counts'] ?? [])->keyBy(fn ($r) => (int) ($r['payment_method_id'] ?? 0));
        $data['counts'] = array_map(fn (int $method) => ['payment_method_id' => $method] + ($given->get($method) ?? []), array_values(array_unique($methods)));

        return $this->totals($data, isset($data['id']) ? (int) $data['id'] : null);
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $open = DB::table('pos_shifts')->where(['pos_profile_id' => $data['pos_profile_id'], 'cashier_id' => $data['cashier_id'], 'docstatus' => DocStatus::Draft->value])
            ->when($existing, fn ($q) => $q->where('id', '!=', $existing->getKey()))->value('name');
        if ($open) {
            $errors['pos_profile_id'] = __('You already have shift :shift open on this till. Close it first.', ['shift' => $open]);
        }
        foreach ($data['counts'] as $i => $row) {
            foreach (['opening_amount', 'counted_amount'] as $field) {
                if (filled($row[$field] ?? null) && (! Decimal::is($row[$field]) || bccomp((string) $row[$field], '0', 3) < 0)) {
                    $errors["counts.{$i}.{$field}"] = __('Row :n: enter an amount of 0 or more.', ['n' => $i + 1]);
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        $missing = $this->documents->rows($document, 'counts')->filter(fn ($r) => $r->counted_amount === null)
            ->map(fn ($r) => DB::table('payment_methods')->where('id', $r->payment_method_id)->value('method_name'));
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['counts' => __('Count every method before closing the shift: :methods. Enter 0 where there is nothing.', ['methods' => $missing->join(', ')])]);
        }
    }

    /** Closing: the figures are worked out once more (sales may have come in since it was saved) and kept. */
    public function onSubmit(Document $document): void
    {
        $rows = $this->documents->rows($document, 'counts')->map(fn ($r) => $r->getAttributes())->all();
        $data = $this->totals(['counts' => $rows], (int) $document->getKey());
        foreach ($data['counts'] as $row) {
            DB::table('pos_shift_counts')->where('id', $row['id'])->update(['expected_amount' => $row['expected_amount'], 'difference' => $row['difference']]);
        }
        DB::table('pos_shifts')->where('id', $document->getKey())->update([
            'invoice_count' => $data['invoice_count'], 'total_sales' => $data['total_sales'], 'total_difference' => $data['total_difference'],
            'closed_at' => now(), 'status' => 'Closed',
        ]);
    }

    public function onCancel(Document $document): void
    {
        DB::table('pos_shifts')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    /** The open shift of this cashier on this till, if any. */
    public static function openShift(int $profileId, User $user): ?object
    {
        return DB::table('pos_shifts')->where(['pos_profile_id' => $profileId, 'cashier_id' => $user->getKey(), 'docstatus' => DocStatus::Draft->value])->first();
    }

    private function totals(array $data, ?int $shiftId): array
    {
        $moved = $shiftId ? DB::table('payment_entry_lines as l')->join('payment_entries as p', fn ($j) => $j->on('p.id', '=', 'l.parent_id')->where('l.parent_type', 'payment_entry'))
            ->where(['p.pos_shift_id' => $shiftId, 'p.docstatus' => 1])->groupBy('l.payment_method_id')
            ->selectRaw("l.payment_method_id, sum(case when p.payment_type = 'Receive' then l.amount else -l.amount end) as net")->pluck('net', 'payment_method_id') : collect();
        $refunds = $shiftId ? DB::table('sales_returns')->where(['pos_shift_id' => $shiftId, 'docstatus' => 1, 'refund_mode' => 'Refund'])->groupBy('payment_method_id')
            ->selectRaw('payment_method_id, sum(refunded_amount) as total')->pluck('total', 'payment_method_id') : collect();

        $difference = '0';
        foreach ($data['counts'] as $i => $row) {
            $method = (int) $row['payment_method_id'];
            $expected = bcsub(bcadd(bcadd((string) ($row['opening_amount'] ?? '0'), '0', 3), (string) ($moved[$method] ?? '0'), 3), (string) ($refunds[$method] ?? '0'), 3);
            $data['counts'][$i]['expected_amount'] = $expected;
            $data['counts'][$i]['difference'] = Decimal::is($row['counted_amount'] ?? null) ? bcsub((string) $row['counted_amount'], $expected, 3) : null;
            $difference = bcadd($difference, $data['counts'][$i]['difference'] ?? '0', 3);
        }
        $sales = $shiftId ? DB::table('sales_invoices')->where(['pos_shift_id' => $shiftId, 'docstatus' => 1]) : null;
        $returned = $shiftId ? (string) DB::table('sales_returns')->where(['pos_shift_id' => $shiftId, 'docstatus' => 1])->sum('grand_total') : '0';
        $data['invoice_count'] = $sales ? (clone $sales)->count() : 0;
        $data['total_sales'] = bcsub(bcadd((string) ($sales ? $sales->sum('grand_total') : '0'), '0', 3), $returned, 3);
        $data['total_difference'] = $difference;

        return $data;
    }
}
