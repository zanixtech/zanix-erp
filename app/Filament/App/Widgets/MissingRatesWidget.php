<?php

namespace App\Filament\App\Widgets;

use App\Accounting\ExchangeRates;
use App\Filament\App\Pages\Documents\CreateDocument;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Widgets\Widget;

/** "Today's USD rate isn't entered; 1,470 from yesterday is being used" (spec §6.1). */
class MissingRatesWidget extends Widget
{
    protected string $view = 'filament.app.widgets.missing-rates';

    protected static ?int $sort = -5;

    protected int|string|array $columnSpan = 'full';

    public static function dashboardLabel(): string
    {
        return __('Missing exchange rates');
    }

    public static function canView(): bool
    {
        $user = auth()->user();
        $rates = DocType::query()->where('name', 'currency_exchange')->first();

        // Only shown when something is missing, so the dashboard has no empty box.
        return $user instanceof User && $rates && app(Permissions::class)->can($user, $rates, PermissionType::Create)
            && (new static)->reminders() !== [];
    }

    /** @return list<array{company: string, from: string, to: string, rate: ?string, date: ?string, url: string}> */
    public function reminders(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $allowed = app(Permissions::class)->allowedIds($user, DocType::named('company'));
        $codes = Currency::query()->pluck('code', 'id');
        $today = now()->toDateString();
        $list = [];

        foreach (Company::query()->when($allowed !== null, fn ($q) => $q->whereKey($allowed))->orderBy('name')->get() as $company) {
            foreach (app(ExchangeRates::class)->missingToday($company) as $missing) {
                $list[] = [
                    'company' => $company->name,
                    'from' => $codes[$missing['currency_id']] ?? '?',
                    'to' => $codes[$company->default_currency_id] ?? '?',
                    'rate' => $missing['rate'],
                    'date' => $missing['date'],
                    'url' => CreateDocument::getUrl(['doctype' => 'currency_exchange']).'?'.http_build_query([
                        'company_id' => $company->id, 'rate_date' => $today,
                        'from_currency_id' => $missing['currency_id'], 'to_currency_id' => $company->default_currency_id,
                    ]),
                ];
            }
        }

        return $list;
    }
}
