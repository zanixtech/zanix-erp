<?php

namespace App\Filament\App\Pages;

use App\Filament\MovedToReact;
use App\Models\DocType;
use App\Navigation\SidebarLayout;
use App\Pos\HeldSale;
use App\Pos\HeldSales;
use Filament\Actions\Action;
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

/**
 * Offline till sales that couldn't be recorded (spec §6.4: never lost): what
 * the till sold, why it was held, and Retry once the reason is fixed.
 */
class PosHoldsPage extends Page implements HasTable
{
    use InteractsWithTable;
    use MovedToReact;

    protected static ?string $slug = 'pos-held-sales';

    public static function canAccess(): bool
    {
        return HeldSales::canReview(auth()->user());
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
        return ($waiting = HeldSales::waiting()) ? (string) $waiting : null;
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
                TextColumn::make('shift')->label(__('Shift'))->state(fn (HeldSale $r) => HeldSales::shift($r)),
                TextColumn::make('what')->label(__('Sold'))->wrap()->state(fn (HeldSale $r) => HeldSales::describe($r)),
                TextColumn::make('cash')->label(__('Cash taken'))->state(fn (HeldSale $r) => HeldSales::cash($r)),
                TextColumn::make('error')->label(__('Why it was held'))->wrap(),
            ])
            ->recordActions([
                Action::make('retry')->label(__('Retry'))->icon('heroicon-o-arrow-path')
                    ->action(fn (HeldSale $record) => HeldSales::retry($record)->send()),
                Action::make('resolve')->label(__('Mark resolved'))->icon('heroicon-o-check')->requiresConfirmation()
                    ->modalDescription(__('Only when the sale was recorded some other way.'))
                    ->action(fn (HeldSale $record) => HeldSales::resolve($record, auth()->user())),
            ]);
    }
}
