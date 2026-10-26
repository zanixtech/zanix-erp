<?php

namespace App\Filament\Owner\Widgets;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Trials ending in the next two weeks (spec §8.2): who to call. */
class TrialsEnding extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Trials ending in the next 14 days'))
            ->query(fn () => Tenant::query()->with('domains')->where('status', TenantStatus::Trial)->where('trial_ends_at', '<=', now()->addDays(14))->orderBy('trial_ends_at'))
            ->paginated(false)
            ->emptyStateHeading(__('No trial ends in the next 14 days'))
            ->columns([
                TextColumn::make('name')->label(__('Customer')),
                TextColumn::make('address')->label(__('Address'))->state(fn (Tenant $r) => $r->subdomain()),
                TextColumn::make('trial_ends_at')->label(__('Trial ends'))->date()->description(fn (Tenant $r) => $r->trial_ends_at?->diffForHumans()),
                TextColumn::make('created_at')->label(__('Signed up'))->date(),
            ]);
    }
}
