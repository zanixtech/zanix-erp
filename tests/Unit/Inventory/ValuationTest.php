<?php

namespace Tests\Unit\Inventory;

use App\Inventory\Valuation;
use PHPUnit\Framework\TestCase;

class ValuationTest extends TestCase
{
    public function test_fifo_takes_the_oldest_lot_first(): void
    {
        $state = ['qty' => '0', 'value' => '0.000', 'rate' => '0', 'queue' => []];
        $state = Valuation::apply('FIFO', $state, '10', '100');
        $state = Valuation::apply('FIFO', $state, '10', '200');
        $state = Valuation::apply('FIFO', $state, '-15', null);

        $this->assertSame(['5.000000', '1000.000', [['5.000000', '200']]], [$state['qty'], $state['value'], $state['queue']]);
    }

    public function test_fifo_without_a_queue_starts_from_the_stock_at_its_average_cost(): void
    {
        // As ERPNext's batch-wise valuation leaves it: 354 in stock worth 4,012,000, and no queue.
        $imported = ['qty' => '354.000000', 'value' => '4012000.000', 'rate' => '11333.333333333', 'queue' => []];

        $in = Valuation::apply('FIFO', $imported, '24', '11333.333333333');
        $this->assertSame(['378.000000', '4284000.000'], [$in['qty'], $in['value']], 'A return of 24 adds their cost to what was there');

        $out = Valuation::apply('FIFO', $imported, '-54', null);
        $this->assertSame(['300.000000', '3400000.000'], [$out['qty'], $out['value']], 'A sale takes the average cost');
    }
}
