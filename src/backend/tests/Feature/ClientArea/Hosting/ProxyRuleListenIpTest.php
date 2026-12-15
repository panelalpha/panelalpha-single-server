<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A client's proxy rule listens on every address of its project: `listen_ip`
 * is null (what the CA sends) or `*`. An address the host does not hold would
 * fail `nginx -t` of the shared proxy config for every site on the host. REST
 * and MCP `proxy_rule_create` share this request.
 */
class ProxyRuleListenIpTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['template' => 'dind']]),
        ]])]);
// CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
    }

    /** @return array<string, mixed> */
    private static function rule(mixed $listenIp): array
    {
        return [
            'transport' => 'tcp',
            'listen_ip' => $listenIp,
            'listen_port' => 19700,
            'upstream_host' => 'site1',
            'upstream_port' => 8080,
        ];
    }

    public function test_a_client_address_is_refused_before_the_engine_is_asked(): void
    {
        $user = User::factory()->create();
        $this->application($user);

        foreach ([TestNetwork::public(9), TestNetwork::private(5), TestNetwork::ANY, '::', 'any'] as $listenIp) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
                ->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', self::rule($listenIp))
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:1096 (errors)
                ->assertJsonValidationErrors(['listen_ip']);
        }

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/api/proxy-rules'));
    }

    public function test_every_address_of_the_project_is_still_accepted(): void
    {
        $user = User::factory()->create();
        $this->application($user);

        // Engine: core/app/Http/Controllers/User/ProxyRuleController.php:103 -> proxy-rules store
        Http::fake(['engine.example.com/api/proxy-rules' => Http::response(['data' => ['id' => 3]])]);

        foreach ([null, '*'] as $listenIp) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
                ->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', self::rule($listenIp))
                ->assertStatus(201);
        }

        $this->assertCount(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/proxy-rules')));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/proxy-rules')
            && $request['listen_ip'] === '*'
            && $request['username'] === 'site1');
    }
}
