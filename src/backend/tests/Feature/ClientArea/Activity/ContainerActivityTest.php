<?php

namespace Tests\Feature\ClientArea\Activity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A container action is in the Logs of the project it ran on, though its route
 * names the project {accountId}.
 */
final class ContainerActivityTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string, array<string, string>, string}>
     */
    public static function actions(): array
    {
        return [
            'the whole project' => ['action', ['action' => 'stop'], 'user.hosting.service_container.project_action'],
            'one container' => ['app/action', ['action' => 'restart', 'container' => 'app'], 'user.hosting.service_container.service_action'],
        ];
    }

    /**
     * @param  array<string, string>  $payload
     */
    #[DataProvider('actions')]
    public function test_a_container_action_is_in_its_projects_logs(string $path, array $payload, string $action): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ContainerController.php:106 -> containers projectAction
            'engine.example.com/api/projects/site1/containers/action' => Http::response(['exit_code' => 0, 'stdout' => 'ok', 'stderr' => '']),
            // Engine: core/app/Http/Controllers/User/ContainerController.php:106 -> containers serviceAction
            'engine.example.com/api/projects/site1/containers/app/action' => Http::response(['exit_code' => 0, 'stdout' => 'ok']),
            '*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:100
            ->postJson('/api/services/'.VirtualService::ID."/containers/{$application->id}/{$path}", ['action' => $payload['action']])
            ->assertOk();

        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:48
        // CA reads: src/frontend/client-area/src/entities/project/ui/logs/instance-log.ts:267 (`payload.action`, `payload.container`)
        $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/logs")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.action', $action)
            ->assertJsonPath('data.0.payload', $payload);
    }

    public function test_a_refused_container_action_is_not_logged(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/ContainerController.php:106 -> refuseNonContainerProject
            'engine.example.com/api/projects/site1/containers/action' => Http::response(['message' => 'Not a container project.'], 403),
            '*' => Http::response(['data' => []]),
        ]);

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:100
        $this->actingAs($user)
            ->postJson('/api/services/'.VirtualService::ID."/containers/{$application->id}/action", ['action' => 'stop'])
            ->assertStatus(422);

        $this->assertSame(0, ActivityLog::query()->count());
    }
}
