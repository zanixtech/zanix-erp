<?php

namespace App\Filament\Portal\Pages;

use App\Models\DocType;
use App\Models\Document;
use App\Models\PortalUser;
use App\Printing\Money;
use Filament\Actions\Action;
use Filament\Pages\Page;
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
use Illuminate\Support\Facades\DB;

/** A customer's invoices in the portal (spec §6.3): what they bought, what they owe, and the PDF. */
class MyInvoices extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = '';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'invoices';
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
        $owed = $this->invoices()->where('outstanding_amount', '>', 0)->join('currencies', 'currencies.id', '=', 'sales_invoices.currency_id')
            ->groupBy('currencies.code', 'currencies.fraction_digits')->selectRaw('currencies.code, currencies.fraction_digits, sum(outstanding_amount) as owed, '
                .'sum(case when due_date < ? then outstanding_amount else 0 end) as overdue', [now()->toDateString()])->get();
        $line = $owed->isEmpty() ? __('Nothing is owed. Thank you!')
            : $owed->map(fn ($r) => __('Owed: :owed :currency (overdue: :overdue).', ['owed' => Money::format((string) $r->owed, (int) $r->fraction_digits),
                'currency' => $r->code, 'overdue' => Money::format((string) $r->overdue, (int) $r->fraction_digits)]))->join(' ');

        return $schema->components([Text::make($line), EmbeddedTable::make()]);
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
                TextColumn::make('company')->label(__('From'))->state(fn (Document $r) => DB::table('companies')->where('id', $r->company_id)->value('name')),
                TextColumn::make('grand_total')->label(__('Total'))->state(fn (Document $r) => $this->money($r, (string) $r->grand_total)),
                TextColumn::make('outstanding_amount')->label(__('Owed'))->state(fn (Document $r) => $this->money($r, (string) $r->outstanding_amount)),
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

    /** Only this customer's submitted invoices: never anyone else's. */
    private function invoices(): Builder
    {
        return Document::for(DocType::named('sales_invoice'))->newQuery()->where(['sales_invoices.customer_id' => $this->user()->customer_id, 'sales_invoices.docstatus' => 1]);
    }

    private function user(): PortalUser
    {
        /** @var PortalUser */
        return auth('portal')->user();
    }

    private function money(Document $invoice, string $amount): string
    {
        $currency = DB::table('currencies')->where('id', $invoice->currency_id)->first(['code', 'fraction_digits']);

        return Money::format($amount, (int) ($currency->fraction_digits ?? 0)).' '.($currency->code ?? '');
    }
}
