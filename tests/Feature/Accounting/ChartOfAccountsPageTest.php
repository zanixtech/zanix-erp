<?php

namespace Tests\Feature\Accounting;

use App\Accounting\ChartTree;
use App\Metadata\DocumentService;

class ChartOfAccountsPageTest extends AccountingTestCase
{
    public function test_the_tree_lists_every_account_in_number_order_with_its_parent(): void
    {
        $nodes = collect(app(ChartTree::class)->nodes($this->company));

        $this->assertCount(53, $nodes);
        $this->assertSame('1000', $nodes->first()['number']);
        $cash = $nodes->firstWhere('number', '1110');
        $this->assertSame($this->account('1100')->id, $cash['parent']);
        $this->assertFalse($cash['group']);
        $this->assertTrue($nodes->firstWhere('number', '1100')['group']);
        $this->assertSame('', $cash['balance'], 'No postings, no balance');
    }

    public function test_balances_roll_up_to_every_parent_group(): void
    {
        app(DocumentService::class)->submit($this->journal([['5300', '1500000', '0'], ['1110', '0', '1500000']]), $this->admin);

        $nodes = collect(app(ChartTree::class)->nodes($this->company))->keyBy('number');

        $this->assertStringContainsString('1,500,000', $nodes['5300']['balance']);
        $this->assertStringContainsString('1,500,000', $nodes['5000']['balance'], 'The expense group carries its children');
        $this->assertTrue($nodes['1110']['negative'], 'Cash paid out with nothing in it is below zero');
        $this->assertTrue($nodes['1000']['negative']);
    }

    public function test_add_sub_account_prefills_the_new_account_form(): void
    {
        $parent = $this->account('5000');

        $values = $this->withoutVite()->get('http://acme.zanix.test/next/d/account/new?'.http_build_query(['parent_account_id' => $parent->id, 'root_type' => 'Expense', 'not_a_field' => 'x']))
            ->assertOk()->inertiaProps('values');

        $this->assertEquals($parent->id, $values['parent_account_id']);
        $this->assertSame('Expense', $values['root_type']);
        $this->assertArrayNotHasKey('not_a_field', $values);
    }
}
