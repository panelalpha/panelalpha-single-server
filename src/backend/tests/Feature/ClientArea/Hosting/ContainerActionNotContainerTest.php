<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A container action on a project that does not run in its own containers
 * (an Engine 403) is the project's state, not an Engine failure: a 422 with the reason.
 */
class ContainerActionNotContainerTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const REFUSAL = 'Container management works only on container projects (template dind).';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_project_action_on_a_project_without_containers_is_a_422(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/ContainerController.php:106 -> containers projectAction
        Http::fake(['engine.example.com/api/projects/site1/containers/action' => Http::response(['message' => self::REFUSAL], 403)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:100
        // CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:1096 (the CA shows the refusal's `message`)
            ->postJson('/api/services/'.VirtualService::ID.'/containers/'.$application->id.'/action', ['action' => 'restart'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Container actions are available for container projects only.');
    }

    public function test_a_service_action_on_a_project_without_containers_is_a_422(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/ContainerController.php:106 -> containers projectAction
        Http::fake(['engine.example.com/api/projects/site1/containers/web/action' => Http::response(['message' => self::REFUSAL], 403)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:105
        // CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:1096 (the CA shows the refusal's `message`)
            ->postJson('/api/services/'.VirtualService::ID.'/containers/'.$application->id.'/web/action', ['action' => 'restart'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Container actions are available for container projects only.');
    }
}
