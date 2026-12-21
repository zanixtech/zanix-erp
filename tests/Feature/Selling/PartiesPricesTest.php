<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Metadata\LinkOptions;
use App\Models\Account;
use App\Models\DocType;
use App\Models\GlEntry;
use App\Selling\PriceLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class PartiesPricesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $retail;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->retail = $this->documents->create(DocType::named('price_list'), ['price_list_name' => 'Retail', 'currency_id' => $this->company->default_currency_id, 'selling' => true], $this->admin)->id;
    }

    public function test_a_company_starts_with_groups_price_lists_and_party_accounts(): void
    {
        $this->assertSame(['Standard Selling', 'Standard Buying'], DB::table('price_lists')->where('price_list_name', 'like', 'Standard%')->orderBy('id')->pluck('price_list_name')->all());
        $this->assertSame(['Individual', 'Commercial'], DB::table('customer_groups')->whereNotNull('parent_customer_group_id')->orderBy('id')->pluck('customer_group_name')->all());
        $this->assertSame(['1130', '2110', '4100'], array_map(fn ($id) => Account::query()->find($id)?->account_number,
            [$this->company->refresh()->default_receivable_account_id, $this->company->default_payable_account_id, $this->company->default_income_account_id]));
    }

    public function test_customers_have_a_code_a_translatable_name_and_credit_limits_per_company(): void
    {
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'CUST-JAFF', 'customer_name' => 'Jaff Home', 'phone' => '٠٧٥٠١٢٣٤٥٦٧',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id'),
            'credit_limits' => [['company_id' => $this->company->id, 'credit_limit' => '5000000']], '_translations' => ['customer_name' => ['ar' => 'جاف هوم']]], $this->admin);

        $this->assertSame('07501234567', $customer->phone, 'Digits are normalised');
        $this->assertSame([$customer->id], array_keys(app(LinkOptions::class)->search('customer', 'جاف')));
        $this->assertSame([$customer->id], array_keys(app(LinkOptions::class)->search('customer', '0750123')), 'Found by phone too');

        try {
            $this->documents->update($customer, ['credit_limits' => [['company_id' => $this->company->id, 'credit_limit' => '1'], ['company_id' => $this->company->id, 'credit_limit' => '-5']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 2: this company already has a limit in row 1.', $e->errors()['credit_limits.1.company_id'][0]);
            $this->assertSame('Row 2: a credit limit can\'t be negative (leave it empty for unlimited).', $e->errors()['credit_limits.1.credit_limit'][0]);
        }
    }

    public function test_prices_by_unit_date_and_template(): void
    {
        $carton = (int) DB::table('uoms')->where('uom_name', 'Carton')->value('id');
        $water = $this->item('WATER', 'Water bottle', ['uoms' => [['uom_id' => $carton, 'conversion_factor' => '24']]]);
        $this->price($water, '500');
        $this->price($water, '600', null, now()->addMonth()->toDateString());
        $lookup = app(PriceLookup::class);

        $this->assertSame('500.000', $lookup->rate($water, $this->retail, null, now()->toDateString())['rate']);
        $this->assertSame('600.000', $lookup->rate($water, $this->retail, null, now()->addMonths(2)->toDateString())['rate'], 'Next month\'s price entered ahead');
        $this->assertSame('12000.000', $lookup->rate($water, $this->retail, $carton, now()->toDateString())['rate'], 'A carton is 24 bottles');

        $this->price($water, '11000', $carton);
        $this->assertSame(['rate' => '11000.000', 'from' => 'unit'], $lookup->rate($water, $this->retail, $carton, now()->toDateString()), 'A carton price of its own wins');

        $template = $this->item('SHIRT', 'Shirt', ['has_variants' => true, 'attributes' => [['attribute_id' => $this->sizeAttribute()]]]);
        $variant = $this->item('SHIRT-L', 'Shirt (L)', ['variant_of_id' => $template, 'attributes' => [['attribute_id' => $this->sizeAttribute(), 'attribute_value' => 'L']]]);
        $this->price($template, '25000');
        $this->assertSame(['rate' => '25000.000', 'from' => 'template'], $lookup->rate($variant, $this->retail, null, now()->toDateString()));
        $this->assertNull($lookup->rate($water, DB::table('price_lists')->where('price_list_name', 'Standard Buying')->value('id'), null, now()->toDateString()));
    }

    public function test_price_rules(): void
    {
        $water = $this->item('WATER', 'Water bottle');
        $this->price($water, '500');

        try {
            $this->price($water, '550');
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringStartsWith('This item already has a price in this list for this unit and date.', $e->errors()['price_list_rate'][0]);
        }
        try {
            $this->price($water, '1', (int) DB::table('uoms')->where('uom_name', 'Box')->value('id'));
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Water bottle has no conversion for this unit. Add it under the item\'s Other Units first.', $e->errors()['uom_id'][0]);
        }
    }

    public function test_ledger_lines_can_name_their_party_and_reversals_keep_it(): void
    {
        $customer = $this->documents->create(DocType::named('customer'), ['name' => 'C1', 'phone' => self::uniquePhone(), 'customer_name' => 'One',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Individual')->value('id')], $this->admin);
        $entry = $this->documents->create(DocType::named('journal_entry'), ['accounts' => [
            ['account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '1130'])->value('id'), 'debit_in_account_currency' => '1000'],
            ['account_id' => Account::query()->where(['company_id' => $this->company->id, 'account_number' => '4100'])->value('id'), 'credit_in_account_currency' => '1000'],
        ]], $this->admin);
        $this->documents->submit($entry, $this->admin);
        GlEntry::query()->where('voucher_id', $entry->id)->where('debit', '>', 0)->update(['party_type' => 'customer', 'party_id' => $customer->id]);

        $this->documents->cancel($entry->refresh(), $this->admin);

        $this->assertSame(2, GlEntry::query()->where(['party_type' => 'customer', 'party_id' => $customer->id])->count(), 'The reversal names the customer too');
    }

    private function item(string $code, string $name, array $extra = []): int
    {
        return $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }

    private function price(int $item, string $rate, ?int $uom = null, ?string $from = null): void
    {
        $this->documents->create(DocType::named('item_price'), ['item_id' => $item, 'price_list_id' => $this->retail, 'price_list_rate' => $rate, 'uom_id' => $uom, 'valid_from' => $from], $this->admin);
    }

    private function sizeAttribute(): int
    {
        return DB::table('item_attributes')->where('attribute_name', 'Size')->value('id')
            ?? $this->documents->create(DocType::named('item_attribute'), ['attribute_name' => 'Size', 'values' => [['attribute_value' => 'L', 'abbreviation' => 'L']]], $this->admin)->id;
    }
}
