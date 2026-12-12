<?php

namespace App\Filament\Portal\Pages;

use App\Filament\MovedToReact;
use App\Models\Document;
use App\Models\PortalUser;
use App\Portal\PortalInvoices;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;

/** A customer's invoices in the portal (spec §6.3): what they bought, what they owe, and the PDF. */
class MyInvoices extends Page implements HasTable
{
    use InteractsWithTable, MovedToReact;

    protected static ?string $slug = '';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'invoices';
    }

    protected static function reactPath(): string
    {
        return 'portal';
    }

    /** The old address (and /portal) open the React screen. */
    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        Route::redirect(static::getRoutePath($panel), '/next/portal')
            ->middleware(static::getRouteMiddleware($panel))
            ->name(static::getRelativeRouteName($panel));
    }

    public static function getNavigationLabel(): string
    {
        return __('My invoices');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Invoices of :customer', ['customer' => $this->user()->customerName()]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Text::make(app(PortalInvoices::class)->summary($this->user())), EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->invoices()->select('sales_invoices.*'))
            ->defaultSort('posting_date', 'desc')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('name')->label(__('Invoice'))->searchable(),
                TextColumn::make('posting_date')->label(__('Date'))->date()->sortable(),
                TextColumn::make('due_date')->label(__('Due'))->date()->sortable(),
                TextColumn::make('company')->label(__('From'))->state(fn (Document $r) => app(PortalInvoices::class)->company($r)),
                TextColumn::make('grand_total')->label(__('Total'))->state(fn (Document $r) => app(PortalInvoices::class)->money($r, (string) $r->grand_total)),
                TextColumn::make('outstanding_amount')->label(__('Owed'))->state(fn (Document $r) => app(PortalInvoices::class)->money($r, (string) $r->outstanding_amount)),
                TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (?string $state) => __($state ?? ''))
                    ->color(fn (?string $state) => match ($state) {
                        'Paid' => 'success', 'Partly Paid' => 'warning', default => 'gray'
                    }),
            ])
            ->filters([TernaryFilter::make('owed')->label(__('Owed'))->queries(
                true: fn (Builder $q) => $q->where('outstanding_amount', '>', 0),
                false: fn (Builder $q) => $q->where('outstanding_amount', '<=', 0),
            )])
            ->recordActions([
                Action::make('pdf')->label(__('PDF'))->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (Document $r) => route('zanix.portal.invoice', ['subdomain' => request()->route('subdomain'), 'id' => $r->getKey()]), shouldOpenInNewTab: true),
            ]);
    }

    private function invoices(): Builder
    {
        return app(PortalInvoices::class)->query($this->user());
    }

    private function user(): PortalUser
    {
        /** @var PortalUser */
        return auth('portal')->user();
    }
}
