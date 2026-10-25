<?php

namespace Tests\Feature\Accounting;

use App\Accounting\Taxes\TaxCalculator;
use App\Metadata\DocumentService;
use App\Models\DocType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaxesTest extends AccountingTestCase
{
    private DocumentService $documents;

    private int $taxAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->company->forceFill(['taxes_enabled' => true])->save();
        $this->taxAccount = $this->account('2140')->id;
    }

    public function test_a_tax_added_on_top(): void
    {
        $result = $this->compute([['amount' => '100000'], ['amount' => '50000']], [['account_id' => $this->taxAccount, 'rate' => '10']]);

        $this->assertSame(['150000.000', '15000.000', '165000.000'], [$result['net_total'], $result['total_taxes'], $result['grand_total']]);
        $this->assertSame('15000.000', $result['taxes'][0]['tax_amount']);
    }

    public function test_a_tax_included_in_the_price_adds_up_to_what_the_customer_pays(): void
    {
        $result = $this->compute([['amount' => '33.333'], ['amount' => '33.333'], ['amount' => '33.334']], [['account_id' => $this->taxAccount, 'rate' => '15', 'included_in_price' => true]]);

        $this->assertSame('100.000', $result['grand_total'], 'Nothing added: the prices already include the tax');
        $this->assertSame('13.043', $result['taxes'][0]['tax_amount']);
        $this->assertSame('86.957', $result['net_total']);
        $this->assertSame('86.957', bcadd(bcadd($result['lines'][0]['net_amount'], $result['lines'][1]['net_amount'], 3), $result['lines'][2]['net_amount'], 3), 'Line nets add up to the net total');
    }

    public function test_items_and_item_groups_carry_their_own_rates(): void
    {
        // Iraqi sales tax: none by default, 20% on recharge cards (spec §6.1).
        $cards = $this->documents->create(DocType::named('item_tax_template'), ['template_name' => 'Recharge cards 20%', 'company_id' => $this->company->id,
            'rates' => [['account_id' => $this->taxAccount, 'rate' => '20']]], $this->admin);
        $groups = DocType::named('item_group');
        $root = DB::table('item_groups')->whereNull('parent_item_group_id')->value('id');
        $telecom = $this->documents->create($groups, ['item_group_name' => 'Telecom', 'parent_item_group_id' => $root, 'is_group' => true, 'taxes' => [['item_tax_template_id' => $cards->id]]], $this->admin);
        $cardsGroup = $this->documents->create($groups, ['item_group_name' => 'Cards', 'parent_item_group_id' => $telecom->id], $this->admin);

        $card = $this->item('CARD', $cardsGroup->id);
        $bread = $this->item('BREAD', (int) DB::table('item_groups')->where('item_group_name', 'Products')->value('id'));

        $result = $this->compute([['item_id' => $card, 'amount' => '10000'], ['item_id' => $bread, 'amount' => '1000']], [['account_id' => $this->taxAccount, 'rate' => '0']]);

        $this->assertSame('2000.000', $result['total_taxes'], 'Only the card is taxed, through its group\'s parent');
        $this->assertSame(['20', '0'], [rtrim(rtrim($result['lines'][0]['rates'][$this->taxAccount], '0'), '.'), $result['lines'][1]['rates'][$this->taxAccount]]);
    }

    public function test_no_taxes_when_the_company_has_them_off(): void
    {
        $this->company->forceFill(['taxes_enabled' => false])->save();

        $result = $this->compute([['amount' => '100']], [['account_id' => $this->taxAccount, 'rate' => '10']]);

        $this->assertSame(['100.000', '0.000', []], [$result['grand_total'], $result['total_taxes'], $result['taxes']]);
    }

    public function test_templates_are_checked_and_one_is_default(): void
    {
        try {
            $this->documents->create(DocType::named('tax_template'), ['template_name' => 'Bad', 'company_id' => $this->company->id, 'tax_type' => 'Sales',
                'taxes' => [['account_id' => $this->taxAccount, 'rate' => '10'], ['account_id' => $this->taxAccount, 'rate' => '150']]], $this->admin);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame('Row 2: 2140 · Tax Payable is already in row 1.', $e->errors()['taxes.1.account_id'][0]);
            $this->assertSame('Row 2: the rate is a percentage from 0 to 100.', $e->errors()['taxes.1.rate'][0]);
        }

        $first = $this->template('Sales tax', true);
        $second = $this->template('Sales tax 2', true);
        $this->assertSame([false, true], [(bool) DB::table('tax_templates')->where('id', $first)->value('is_default'), (bool) DB::table('tax_templates')->where('id', $second)->value('is_default')]);
    }

    private function compute(array $lines, array $taxes): array
    {
        return app(TaxCalculator::class)->compute($this->company->refresh(), $lines, $taxes);
    }

    private function item(string $code, int $group): int
    {
        return $this->documents->create(DocType::named('item'), ['name' => $code, 'item_name' => $code, 'item_group_id' => $group,
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
    }

    private function template(string $name, bool $default): int
    {
        return $this->documents->create(DocType::named('tax_template'), ['template_name' => $name, 'company_id' => $this->company->id, 'tax_type' => 'Sales', 'is_default' => $default,
            'taxes' => [['account_id' => $this->taxAccount, 'rate' => '10']]], $this->admin)->id;
    }
}
