<?php

namespace Tests\Feature\Metadata;

use App\Metadata\LinkOptions;
use App\Models\Currency;
use App\Models\DocType;
use App\Support\CurrencyCatalog;
use Illuminate\Validation\ValidationException;

class CurrencyTest extends MetadataTestCase
{
    public function test_every_tenant_gets_the_world_currencies_with_their_display_decimals(): void
    {
        $this->assertGreaterThan(140, Currency::query()->count());
        $this->assertSame(0, Currency::query()->where('code', 'IQD')->value('fraction_digits'));
        $this->assertSame(2, Currency::query()->where('code', 'USD')->value('fraction_digits'));
        $this->assertSame('Iraqi Dinar', Currency::query()->where('code', 'IQD')->value('currency_name'));
        $this->assertFalse(Currency::query()->where('code', 'XAU')->exists(), 'No metals, funds or test codes');
        $this->assertContains('IQD', CurrencyCatalog::activeCodes());
    }

    public function test_only_enabled_currencies_are_offered_in_links(): void
    {
        $options = app(LinkOptions::class)->search('currency', null);

        $this->assertEqualsCanonicalizing(['IQD · Iraqi Dinar', 'USD · US Dollar'], array_values($options));

        Currency::query()->where('code', 'EUR')->update(['is_enabled' => true]);
        $this->assertContains('EUR · Euro', app(LinkOptions::class)->search('currency', 'eur'));
    }

    public function test_company_default_currency_is_chosen_from_the_list(): void
    {
        $this->assertSame('link', DocType::named('company')->field('default_currency_id')->fieldtype->value);

        $this->withoutVite();
        $this->get('http://acme.zanix.test/next/d/company/links/default_currency_id?q=usd')->assertOk()
            ->assertExactJson([['value' => (string) $this->currencyId('USD'), 'label' => 'USD · US Dollar']]);
        $this->post('http://acme.zanix.test/next/d/company', ['values' => ['name' => 'Jaff Home', 'abbreviation' => 'JH', 'default_currency_id' => $this->currencyId('USD')]])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('companies', ['name' => 'Jaff Home', 'default_currency_id' => $this->currencyId('USD')], 'tenant');
    }

    public function test_provisioning_rejects_an_unknown_currency_with_a_clear_message(): void
    {
        try {
            $this->provisionTenant('other', ['companyName' => 'Other', 'adminEmail' => 'o@other.test', 'currency' => 'ABC']);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('"ABC" is not a currency code in use today. Use a three-letter ISO code, for example IQD or USD.', $e->errors()['currency'][0]);
        }
    }
}
