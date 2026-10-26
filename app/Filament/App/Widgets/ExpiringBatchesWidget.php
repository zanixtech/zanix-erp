<?php

namespace App\Filament\App\Widgets;

use App\Filament\App\Pages\ReportPage;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\DB;

/** Batches with stock that expire within 30 days, or already have (spec §6.2: batches with expiry dates). */
class ExpiringBatchesWidget extends Widget
{
    public const DAYS = 30;

    protected string $view = 'filament.app.widgets.expiring-batches';

    protected static ?int $sort = -4;

    protected int|string|array $columnSpan = 'full';

    public static function dashboardLabel(): string
    {
        return __('Batches expiring soon');
    }

    public static function canView(): bool
    {
        $user = auth()->user();
        $items = DocType::query()->where('name', 'item')->first();

        return $user instanceof User && $items && app(Permissions::class)->can($user, $items, PermissionType::Read)
            && (new static)->batches() !== [];
    }

    /** @return list<object{code: string, item_name: string, batch_no: string, expiry_date: string, warehouse_name: string, qty: string}> */
    public function batches(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $companies = app(Permissions::class)->allowedIds($user, DocType::named('company'));

        return DB::table('stock_ledger_entries as e')
            ->join('batches as b', 'b.id', '=', 'e.batch_id')->join('items', 'items.id', '=', 'e.item_id')->join('warehouses as w', 'w.id', '=', 'e.warehouse_id')
            ->where('e.is_cancelled', false)->whereNotNull('b.expiry_date')->where('b.expiry_date', '<=', now()->addDays(self::DAYS)->toDateString())
            ->when($companies !== null, fn ($q) => $q->whereIn('e.company_id', $companies))
            ->groupBy('items.name', 'items.item_name', 'b.batch_no', 'b.expiry_date', 'w.warehouse_name')->havingRaw('sum(e.actual_qty) > 0')
            ->orderBy('b.expiry_date')->limit(10)
            ->selectRaw('items.name as code, items.item_name, b.batch_no, b.expiry_date, w.warehouse_name, sum(e.actual_qty) as qty')
            ->get()->all();
    }

    public function reportUrl(): string
    {
        return ReportPage::getUrl(['report' => 'batch-balance']);
    }
}
