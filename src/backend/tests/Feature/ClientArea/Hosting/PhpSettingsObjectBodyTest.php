<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The PHP settings are a list of directive rows, and the Engine takes an empty
 * map as "remove every directive". A JSON object is no list, also when it is
 * empty or keyed `0`, so it is refused and nothing is sent.
 */
final class PhpSettingsObjectBodyTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function objectBodies(): array
    {
        return [
            'an empty object' => ['{}'],
            'an object keyed 0' => ['{"0":{"directive":"memory_limit","value":"128M"}}'],
        ];
    }

    #[DataProvider('objectBodies')]
    public function test_a_json_object_body_is_refused_and_no_setting_is_removed(string $body): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list; core/app/Http/Controllers/DomainController.php:128 -> setPhpDirectives
        Http::fake([
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'addon', 'details' => []],
            ]]),
            'engine.example.com/api/domains/site1.example.com/php-directives' => Http::response(null, 204),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/developer-settings.api.ts:91
            ->call('PUT', "/api/server-accounts/{$application->id}/domains/site1.example.com/php-settings", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/developer-settings/PhpSettingsModal.vue:381 (errors group loop)
            ->assertJsonValidationErrors('settings');

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }
}
