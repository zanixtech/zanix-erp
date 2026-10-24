<?php

namespace Tests\Feature\Accounting;

use App\Accounting\ExchangeRates;
use App\Filament\App\Widgets\MissingRatesWidget;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Permissions\UserManager;
use Livewire\Livewire;

class MissingRatesTest extends AccountingTestCase
{
    public function test_a_currency_in_use_without_todays_rate_is_reminded_with_the_rate_used(): void
    {
        $this->assertSame([], app(ExchangeRates::class)->missingToday($this->company), 'Nothing foreign, nothing to remind');

        Account::query()->create(['company_id' => $this->company->id, 'account_number' => '1122', 'account_name' => 'Bank USD',
            'parent_account_id' => $this->account('1120')->id, 'root_type' => 'Asset', 'account_currency_id' => $this->currencyId('USD')]);
        $this->assertSame([['currency_id' => $this->currencyId('USD'), 'rate' => null, 'date' => null]], app(ExchangeRates::class)->missingToday($this->company));

        $this->rate(now()->subDay()->toDateString(), '1470');
        $this->assertSame([['currency_id' => $this->currencyId('USD'), 'rate' => '1470', 'date' => now()->subDay()->toDateString()]], app(ExchangeRates::class)->missingToday($this->company));

        Livewire::test(MissingRatesWidget::class)
            ->assertSee('Acme Trading: no USD → IQD rate for today, so 1470 from '.now()->subDay()->toDateString().' is being used.')
            ->assertSee('rate_date='.now()->toDateString(), false)
            ->assertSee('from_currency_id='.$this->currencyId('USD'), false);

        $this->rate(now()->toDateString(), '1475');
        $this->assertSame([], app(ExchangeRates::class)->missingToday($this->company));
        $this->assertFalse(MissingRatesWidget::canView(), 'Nothing missing: no empty box on the dashboard');
    }

    public function test_a_rate_typed_the_other_way_round_counts(): void
    {
        $this->rate(now()->subDays(3)->toDateString(), '1470');
        app(DocumentService::class)->create(DocType::named('currency_exchange'), ['rate_date' => now()->toDateString(), 'from_currency_id' => $this->currencyId('IQD'), 'to_currency_id' => $this->currencyId('USD'), 'exchange_rate' => '0.00068'], $this->admin);

        $this->assertSame([], app(ExchangeRates::class)->missingToday($this->company));
    }

    public function test_people_who_cannot_enter_rates_are_not_reminded(): void
    {
        $this->rate(now()->subDay()->toDateString(), '1470');
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->assertFalse(MissingRatesWidget::canView());
    }

    private function rate(string $date, string $rate): void
    {
        app(DocumentService::class)->create(DocType::named('currency_exchange'), ['rate_date' => $date, 'from_currency_id' => $this->currencyId('USD'), 'to_currency_id' => $this->currencyId('IQD'), 'exchange_rate' => $rate], $this->admin);
    }
}
