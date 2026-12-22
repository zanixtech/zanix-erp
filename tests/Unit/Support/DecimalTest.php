<?php

namespace Tests\Unit\Support;

use App\Support\Decimal;
use PHPUnit\Framework\TestCase;

class DecimalTest extends TestCase
{
    public function test_it_takes_only_what_bcmath_takes(): void
    {
        foreach (['1500', '-2.5', '+100', '.5', '100.', '0', 1500, 30000.5] as $number) {
            $this->assertTrue(Decimal::is($number), var_export($number, true));
            bcadd((string) $number, '0', 3); // and bcmath takes it
        }
        // is_numeric() says yes to these, and bcmath then throws.
        foreach (['100 ', ' 100', '1e3', '1E3', 1.0E-5, '1,000', 'abc', '', null, [], true, INF] as $odd) {
            $this->assertFalse(Decimal::is($odd), var_export($odd, true));
        }
    }

    public function test_of_writes_numbers_out_in_full(): void
    {
        $this->assertSame('1500', Decimal::of(1500));
        $this->assertSame('30000.5', Decimal::of(30000.5));
        $this->assertSame('0.00001', Decimal::of(1.0E-5), 'A JSON float, written for bcmath');
        $this->assertSame('-2.5', Decimal::of('-2.5'));
        $this->assertNull(Decimal::of(' 100'));
        $this->assertNull(Decimal::of('1e3'));
        $this->assertNull(Decimal::of(NAN));
    }
}
