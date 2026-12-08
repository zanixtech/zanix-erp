<?php

namespace Tests\Unit\Forms;

use App\Forms\Input;
use Tests\TestCase;

class InputTest extends TestCase
{
    public function test_a_field_describes_itself_for_a_react_screen(): void
    {
        $amount = Input::number('amount', 'Amount')->required()->min(0.001)->help('What was paid.')->default(fn () => '12.500');

        $this->assertSame([
            'type' => 'number', 'name' => 'amount', 'label' => 'Amount', 'required' => true, 'visible' => true,
            'help' => 'What was paid.', 'default' => '12.500', 'min' => 0.001,
        ], $amount->toArray([]));
    }

    public function test_options_and_visibility_follow_the_other_fields(): void
    {
        $rate = Input::number('rate', 'Rate')->visibleWhen(fn (array $v) => $v['currency'] !== 'USD');
        $year = Input::select('year', 'Year', fn (array $v) => $v['company'] === 1 ? [7 => '2026'] : []);

        $this->assertFalse($rate->toArray(['currency' => 'USD'])['visible']);
        $this->assertTrue($rate->toArray(['currency' => 'IQD'])['visible']);
        $this->assertSame([['value' => '7', 'label' => '2026']], $year->toArray(['company' => 1])['options']);
        $this->assertSame([], $year->optionsFor(['company' => 2]));
    }

    public function test_changing_a_field_sets_the_fields_that_follow_from_it(): void
    {
        $inputs = [
            Input::select('company', 'Company', [1 => 'Acme'])->onChange(fn ($company) => ['year' => null]),
            Input::select('year', 'Year'),
        ];

        $this->assertSame(['company' => 2, 'year' => null], Input::changed($inputs, 'company', ['company' => 2, 'year' => 7]));
        $this->assertSame(['company' => 1, 'year' => 7], Input::changed($inputs, 'year', ['company' => 1, 'year' => 7]));
        $this->assertTrue($inputs[0]->toArray([])['live']);
    }
}
