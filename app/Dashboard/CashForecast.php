<?php

namespace App\Dashboard;

use App\Models\Setting;
use App\Permissions\PermissionType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cash in the next 30 days (Aga, 2027-01-01): today's cash and bank, plus what customers owe on the
 * day it falls due, less what suppliers are owed, with the cheques in hand on their dates. What customers
 * are already late with is left out, because nobody knows when it comes; late bills count as paid today.
 */
final class CashForecast
{
    public const DAYS = 30;

    /** Payments listed in "See every payment". */
    public const LISTED = 300;

    private const SAFE_LEVEL = 'cash_safe_level';

    public function __construct(private readonly HomeFigures $figures) {}

    public function canSee(): bool
    {
        return $this->figures->company() !== null && $this->figures->canReport('balance-sheet')
            && $this->figures->can('sales_invoice') && $this->figures->can('purchase_invoice');
    }

    /** The least a company wants to keep in cash and bank, in its currency; null: not set. */
    public function safeLevel(): ?string
    {
        return Setting::get(self::SAFE_LEVEL, [])[$this->figures->company()?->id] ?? null;
    }

    public function canSetSafeLevel(): bool
    {
        return $this->canSee() && $this->figures->can('company', PermissionType::Write);
    }

    public function setSafeLevel(?string $amount): void
    {
        $levels = Setting::get(self::SAFE_LEVEL, []);
        $levels[$this->figures->company()->id] = $amount;
        Setting::put(self::SAFE_LEVEL, array_filter($levels, fn ($level) => $level !== null));
    }

    /**
     * Each day's expected cash, for the chart, and its lowest day.
     *
     * @return array{start: string, days: list<array{date: string, balance: string}>, lowest: array{date: string, balance: string}, end: string, safeLevel: ?string, short: ?string, covered: bool}
     */
    public function run(): array
    {
        $changes = DB::query()->fromSub($this->payments(), 'p')->groupBy('day')->selectRaw('day, sum(amount) as change')->pluck('change', 'day');
        $balance = $start = $this->figures->cashAndBank();
        $days = [];
        foreach (range(0, self::DAYS) as $i) {
            $date = now()->addDays($i)->toDateString();
            $balance = bcadd($balance, (string) ($changes[$date] ?? '0'), 3);
            $days[] = ['date' => $date, 'balance' => $balance];
        }
        $lowest = array_reduce($days, fn (?array $low, array $day) => $low === null || bccomp($day['balance'], $low['balance'], 3) < 0 ? $day : $low);
        $safe = $this->safeLevel();
        $short = bcsub($safe ?? '0', $lowest['balance'], 3);
        $short = bccomp($short, '0', 3) > 0 ? $short : null;

        return ['start' => $start, 'days' => $days, 'lowest' => $lowest, 'end' => $balance, 'safeLevel' => $safe, 'short' => $short,
            'covered' => $short !== null && bccomp($this->figures->aging()['late'], $short, 3) >= 0];
    }

    /**
     * Every payment the forecast counts, in the order they are expected.
     *
     * @return list<array{day: string, party: ?string, name: string, doctype: string, id: int, amount: string}>
     */
    public function entries(): array
    {
        return DB::query()->fromSub($this->payments(), 'p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->orderBy('p.day')->orderByRaw('abs(p.amount) desc')->orderBy('p.name')->limit(self::LISTED)
            ->selectRaw('p.day, coalesce(c.customer_name, s.supplier_name) as party, p.name, p.doctype, p.id, p.amount')
            ->get()->map(fn (object $row) => (array) $row)->all();
    }

    /** Money in (+) and out (-) from today on, by the day it is expected. */
    private function payments(): Builder
    {
        $today = now()->toDateString();
        $end = Carbon::parse($today)->addDays(self::DAYS)->toDateString();

        $in = DB::query()->fromSub($this->figures->owed('sales'), 'o')->whereBetween('o.due', [$today, $end])
            ->selectRaw('o.id, o.name, o.doctype, o.party_id as customer_id, null::bigint as supplier_id, o.due as day, o.amount');
        $out = DB::query()->fromSub($this->figures->owed('purchase'), 'o')->where('o.due', '<=', $end)
            ->selectRaw('o.id, o.name, o.doctype, null::bigint, o.party_id, greatest(o.due, ?::date), -o.amount', [$today]);
        $cheques = $this->figures->companyRows('cheque')->where('status', 'In Hand')->where('cheque_date', '<=', $end)
            ->selectRaw("id, name, 'cheque', customer_id, supplier_id, greatest(cheque_date, ?::date), case when direction = 'Received' then amount else -amount end", [$today]);

        return $in->unionAll($out)->unionAll($cheques);
    }
}
