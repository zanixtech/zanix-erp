<?php

namespace Tests\Unit\Support;

use App\Support\Digits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DigitsTest extends TestCase
{
    #[DataProvider('strings')]
    public function test_it_converts_eastern_digits_to_western(string $input, string $expected): void
    {
        $this->assertSame($expected, Digits::normalize($input));
    }

    public static function strings(): array
    {
        return [
            'arabic-indic' => ['٠١٢٣٤٥٦٧٨٩', '0123456789'],
            'persian' => ['۰۱۲۳۴۵۶۷۸۹', '0123456789'],
            'mixed with text' => ['فاتورة ١٢٣ - ۴۵ IQD 6', 'فاتورة 123 - 45 IQD 6'],
            'western untouched' => ['INV-2026-0001', 'INV-2026-0001'],
            'empty' => ['', ''],
        ];
    }

    public function test_it_normalises_nested_arrays_and_leaves_other_types(): void
    {
        $this->assertSame(
            ['qty' => '12', 'lines' => [['price' => '2500']], 'n' => 5, 'flag' => true, 'none' => null],
            Digits::normalize(['qty' => '١٢', 'lines' => [['price' => '۲۵۰۰']], 'n' => 5, 'flag' => true, 'none' => null]),
        );
    }
}
