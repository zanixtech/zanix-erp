<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class NormalizeDigitsMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::any('/_test/echo', fn () => response()->json(request()->all()));
    }

    public function test_form_input_and_query_strings_are_normalised(): void
    {
        $this->post('/_test/echo?page=٢', ['qty' => '١٥', 'note' => 'رقم ۷'])
            ->assertJson(['page' => '2', 'qty' => '15', 'note' => 'رقم 7']);
    }

    public function test_json_bodies_are_normalised(): void
    {
        $this->postJson('/_test/echo', ['lines' => [['qty' => '٣', 'rate' => '۱۴۷۰']]])
            ->assertJson(['lines' => [['qty' => '3', 'rate' => '1470']]]);
    }

    public function test_livewire_updates_are_normalised_but_signed_snapshots_are_not(): void
    {
        $snapshot = json_encode(['data' => ['label' => '٥'], 'checksum' => 'abc']);

        $this->postJson('/_test/echo', [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ['data.qty' => '٤٢'],
                'calls' => [['method' => 'save', 'params' => ['۹']]],
            ]],
        ])->assertJson([
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ['data.qty' => '42'],
                'calls' => [['method' => 'save', 'params' => ['9']]],
            ]],
        ]);
    }
}
