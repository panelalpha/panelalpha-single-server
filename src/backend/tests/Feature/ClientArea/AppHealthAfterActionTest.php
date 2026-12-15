<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\TestCase;

/**
 * The app health answer is cached for a minute; an action that changes what
 * runs (a restart, env vars applied) drops it.
 */
final class AppHealthAfterActionTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_container_action_drops_the_cached_health_of_its_project(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/AppHealthController.php:125
            'engine.example.com/api/projects/site1/app/health*' => Http::response(['data' => ['healthy' => true, 'serving' => 'ok', 'ports' => [], 'checks' => []]]),
            // Engine: core/app/Http/Controllers/User/ContainerController.php:106 -> containers projectAction
            'engine.example.com/api/projects/site1/containers/action' => Http::response(['exit_code' => 0, 'stdout' => 'ok', 'stderr' => '']),
            '*' => Http::response(['data' => []]),
        ]);
        $probes = fn (): int => count(Http::recorded(fn (Request $r): bool => str_contains($r->url(), '/app/health')));

        // CA: src/frontend/client-area/src/entities/project/instance-app-health.api.ts:8
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-health')->assertOk();
        $this->assertSame(1, $probes());

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:100
            ->postJson('/api/services/'.VirtualService::ID.'/containers/'.$application->id.'/action', ['action' => 'restart'])
            ->assertOk();

        // CA: src/frontend/client-area/src/entities/project/instance-app-health.api.ts:8
        $this->actingAs($user)->getJson('/api/projects/'.$application->id.'/app-health')->assertOk();
        $this->assertSame(2, $probes(), 'The health read after the restart probed again instead of answering the cached probe.');
    }
}
