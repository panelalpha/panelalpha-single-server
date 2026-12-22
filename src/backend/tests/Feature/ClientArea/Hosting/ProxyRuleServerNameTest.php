<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Engine looks for a duplicate rule by the exact `server_name`, so the
 * panel sends every name in one spelling.
 */
class ProxyRuleServerNameTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function user(): User
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['template' => 'dind']]),
        ]])]);
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        return $user;
    }

    public function test_a_name_typed_in_capitals_reaches_the_engine_in_lower_case(): void
    {
        $user = $this->user();
        // Engine: core/app/Http/Controllers/User/ProxyRuleController.php:103 -> proxy-rules store
        Http::fake(['engine.example.com/api/proxy-rules' => Http::response(['data' => ['id' => 3]], 201)]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
            ->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', [
                'transport' => 'http',
                'listen_port' => 8443,
                'server_name' => 'SITE1.Example.com',
                'upstream_host' => 'site1',
                'upstream_port' => 8080,
            ])
            ->assertCreated();

        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/proxy-rules')
            && $request['server_name'] === 'site1.example.com');
    }
}
