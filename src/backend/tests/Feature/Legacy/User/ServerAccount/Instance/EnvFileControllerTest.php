<?php

namespace Tests\Feature\Legacy\User\ServerAccount\Instance;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's env-file tests.
 */
class EnvFileControllerTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_show_requires_path(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:51
        $response = $this->actingAs($user)->getJson(
            "/api/server-accounts/{$application->id}/instances/0/env-file"
        );

        $response->assertStatus(422);
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvFileView.vue:514
        $response->assertJsonValidationErrors('path');
    }

    public function test_update_rejects_wordpress_instances(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
        $response = $this->actingAs($user)->putJson(
            // The account and the project are the same row, so both ids are the application id.
            "/api/server-accounts/{$application->id}/instances/{$application->id}/env-file",
            [
                'path' => '.env',
                'mode' => 'raw',
                'contents' => "FOO=bar\n",
                'restart' => false,
            ]
        );

        $response->assertStatus(422);
        $this->assertArrayHasKey('app_type', $response->json('errors') ?? []);
    }

    public function test_update_validates_path_must_be_inside_home(): void
    {
        // A classic save writes the file, so the path is checked as in 1.x (EnvFileService::resolvePath).
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Defensive (not an Engine shape): the path is refused before any Engine call.
        Http::fake(['engine.example.com/*' => Http::response(['success' => true])]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
        $response = $this->actingAs($user)->putJson(
            "/api/server-accounts/{$application->id}/instances/{$application->id}/env-file",
            [
                'path' => '../../etc/passwd',
                'mode' => 'raw',
                'contents' => "FOO=bar\n",
                'restart' => false,
            ]
        );

        $response->assertStatus(422);
        $this->assertArrayHasKey('path', $response->json('errors') ?? []);
        Http::assertNothingSent();
    }
}
