<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A container project's env file is the Engine's stored map, which reads an empty value as "remove this variable":
 * a `KEY=` line is refused with its line number before anything is sent, not saved, restarted and lost.
 */
class EnvFileEmptyValueTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function containerApplication(User $user): Application
    {
        return $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
    }

    /** @return array<string, array{string, string}> */
    public static function emptyValueProvider(): array
    {
        return [
            'bare' => ["K=\n", 'Line 1: K has no value.'],
            'quoted' => ["APP_ENV=production\nEMPTY=\"\"\n", 'Line 2: EMPTY has no value.'],
        ];
    }

    #[DataProvider('emptyValueProvider')]
    public function test_a_container_save_with_an_empty_value_is_refused_naming_the_line(string $contents, string $opening): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);

        // Defensive (not an Engine shape): the parse fails before any Engine call.
        Http::fake(['engine.example.com/*' => Http::response(['data' => []])]);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
            ->putJson("/api/server-accounts/{$application->id}/projects/{$application->id}/env-file", [
                'path' => 'project/.env',
                'mode' => 'raw',
                'contents' => $contents,
                'restart' => true,
            ])
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvConfirmModal.vue:186
            ->assertStatus(422);

        $this->assertStringStartsWith($opening, (string) $response->json('errors.contents.0'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/env-vars'));
    }
}
