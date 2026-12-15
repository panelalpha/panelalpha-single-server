<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\ProxyRuleService;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Below 1024 a hosting client may only share the
 * webserver's 80 and 443 with an http rule; nothing is sent to the Engine
 * for any other port there.
 */
class ProxyRulePrivilegedPortTest extends TestCase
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

    /** @return array<string, array{0: string, 1: int}> */
    public static function refused(): array
    {
        return [
            'tcp on port 1' => ['tcp', 1],
            'tcp on port 500' => ['tcp', 500],
            'tcp on port 1023' => ['tcp', 1023],
            'tcp on the webserver port 443' => ['tcp', 443],
            'udp on port 53' => ['udp', 53],
            'http on port 81' => ['http', 81],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_port_below_1024_is_refused(string $transport, int $port): void
    {
        $user = $this->user();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
            ->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', array_filter([
                'transport' => $transport,
                'listen_port' => $port,
                'server_name' => $transport === 'http' ? 'site1.example.com' : null,
                'upstream_host' => 'site1',
                'upstream_port' => 8080,
            ]))
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:1096 (the field errors under the field)
            ->assertJsonPath('errors.listen_port.0', ProxyRuleService::PRIVILEGED_PORT);

        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/proxy-rules'));
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function allowed(): array
    {
        return [
            'http on 80' => ['http', 80],
            'http on 443' => ['http', 443],
            'tcp on 1024' => ['tcp', 1024],
            'udp on 65535' => ['udp', 65535],
        ];
    }

    #[DataProvider('allowed')]
    public function test_the_webserver_ports_for_http_and_ports_from_1024_reach_the_engine(string $transport, int $port): void
    {
        $user = $this->user();
        // Engine: core/app/Http/Controllers/User/ProxyRuleController.php:103 -> proxy-rules store
        Http::fake(['engine.example.com/api/proxy-rules' => Http::response(['data' => ['id' => 3]], 201)]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
            ->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', array_filter([
                'transport' => $transport,
                'listen_port' => $port,
                'server_name' => $transport === 'http' ? 'site1.example.com' : null,
                'upstream_host' => 'site1',
                'upstream_port' => 8080,
            ]))
            ->assertCreated();

        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/proxy-rules')
            && $request['listen_port'] === $port);
    }
}
