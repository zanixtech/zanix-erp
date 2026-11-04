<?php

namespace App\Filament\App\Pages;

use App\Billing\PlanLimits;
use App\Models\DocType;
use App\Models\User;
use App\Navigation\SidebarLayout;
use App\Pos\HeldSale;
use App\Pos\PosSales;
use App\Selling\Approvals;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * Offline till sales that couldn't be recorded (spec §6.4: never lost): what
 * the till sold, why it was held, and Retry once the reason is fixed.
 */
class PosHoldsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'pos-held-sales';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(PlanLimits::class)->allowsModule('pos') && app(Approvals::class)->canApprove($user);
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'pos-held-sales';
    }

    public static function getNavigationSort(): ?int
    {
        return SidebarLayout::itemSort('pos_holds');
    }

    public static function getNavigationGroup(): ?string
    {
        return DocType::moduleLabel('pos');
    }

    public static function getNavigationLabel(): string
    {
        return __('Offline Sales to Review');
    }

    public static function getNavigationBadge(): ?string
    {
        $held = DB::table('pos_offline_holds')->whereNull('resolved_at')->count();
        $flagged = DB::table('sales_invoices')->whereNotNull('pos_review')->whereNull('pos_reviewed_at')->where('docstatus', 1)->count();

        return ($held + $flagged) ? (string) ($held + $flagged) : null;
    }

    public function getTitle(): string|Htmlable
    {
        return __('Offline sales to review');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(__('Sales a till made offline that couldn\'t be recorded when it came back online. Fix the reason (for example receive the stock or open the year), then Retry; or record the sale yourself and mark it resolved. Sales that were recorded but need a look (stock went below zero) are in Reports → Till Sales to Review.')),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => HeldSale::query()->whereNull('resolved_at'))
            ->defaultSort('sold_at')
            ->columns([
                TextColumn::make('sold_at')->label(__('Sold'))->dateTime('Y-m-d H:i'),
                TextColumn::make('shift')->label(__('Shift'))->state(fn (HeldSale $r) => DB::table('pos_shifts')->where('id', $r->pos_shift_id)->value('name').' · '.DB::table('pos_shifts')->where('id', $r->pos_shift_id)->value('cashier')),
                TextColumn::make('what')->label(__('Sold'))->wrap()->state(fn (HeldSale $r) => collect(json_decode($r->payload, true)['lines'] ?? [])
                    ->map(fn ($l) => rtrim(rtrim((string) $l['qty'], '0'), '.').' × '.(DB::table('items')->where('id', $l['item_id'])->value('item_name') ?? '#'.$l['item_id']))->join(', ')),
                TextColumn::make('cash')->label(__('Cash taken'))->state(fn (HeldSale $r) => json_decode($r->payload, true)['cash'] ?? null),
                TextColumn::make('error')->label(__('Why it was held'))->wrap(),
            ])
            ->recordActions([
                Action::make('retry')->label(__('Retry'))->icon('heroicon-o-arrow-path')
                    ->action(function (HeldSale $record) {
                        $shift = DB::table('pos_shifts')->find($record->pos_shift_id);
                        DB::table('pos_offline_holds')->where('id', $record->id)->delete();
                        $result = app(PosSales::class)->syncOffline($shift, json_decode($record->payload, true));
                        $result['status'] === 'done'
                            ? Notification::make()->success()->title(__('Recorded as :name.', ['name' => $result['name']]))->send()
                            : Notification::make()->danger()->title(__('Still held: :error', ['error' => $result['error']]))->send();
                    }),
                Action::make('resolve')->label(__('Mark resolved'))->icon('heroicon-o-check')->requiresConfirmation()
                    ->modalDescription(__('Only when the sale was recorded some other way.'))
                    ->action(fn (HeldSale $record) => DB::table('pos_offline_holds')->where('id', $record->id)->update(['resolved_at' => now(), 'resolved_by' => auth()->user()->name])),
            ]);
    }
}
