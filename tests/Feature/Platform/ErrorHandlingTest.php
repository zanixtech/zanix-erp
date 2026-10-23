<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorHandlingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Route::get('/_test/boom', fn () => throw new RuntimeException('Database exploded'));
    }

    public function test_unexpected_errors_show_a_friendly_message_with_a_reference_code(): void
    {
        $response = $this->get('/_test/boom')->assertStatus(500);

        $response->assertSee('Zanix could not finish this request because of an unexpected error.');
        $response->assertDontSee('Database exploded');
        $this->assertMatchesRegularExpression('/ZX-[A-Z0-9]{8}/', $response->getContent());
    }

    public function test_api_clients_get_the_reference_code_as_json(): void
    {
        $this->getJson('/_test/boom')
            ->assertStatus(500)
            ->assertJsonStructure(['message', 'reference'])
            ->assertJsonPath('reference', fn (string $ref) => (bool) preg_match('/^ZX-[A-Z0-9]{8}$/', $ref));
    }

    public function test_the_log_entry_carries_the_same_reference_code(): void
    {
        Log::spy();

        $reference = $this->getJson('/_test/boom')->json('reference');

        Log::shouldHaveReceived('error')->withArgs(
            fn ($message, $context = []) => ($context['reference'] ?? null) === $reference
        )->once();
    }
}
