<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Closure;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\ServerTypes;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Contracts\EngineTransport;
use PanelAlpha\EngineClient\EngineConnection;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Edge Cache page of a project (old `EdgeCacheController`):
 * the old requests and answers, the old privilege and activity names. Only a
 * WP Cloud server has an edge cache; here it is a server whose transport
 * answers the `edge-cache` paths as edition-multi's WP Cloud transport does
 * (edition-multi `WpCloudServerTest` covers WP Cloud's own API). A project on
 * an Engine is refused with the old-style 422 and the Engine is not asked.
 */
final class EdgeCacheTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> the calls the WP Cloud server got */
    private array $calls = [];

    /** @var array{enabled: bool, until: int} the site's edge cache */
    private array $edgeCache = ['enabled' => false, 'until' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    /**
     * The project's server is a WP Cloud server whose transport answers the
     * edge cache from `$edgeCache`; any other call is a 404.
     */
    private function onWpCloud(): void
    {
        $this->app->instance(ServerTypes::class, new class implements ServerTypes
        {
            public function ofServer(?int $serverId): string
            {
                return ServerTypes::WP_CLOUD;
            }

            public function offersControlPanelSso(?int $serverId): bool
            {
                return false;
            }

            public function changesSftpAccessType(?int $serverId): bool
            {
                return false;
            }

            public function newProjectEntries(?int $serverId): array
            {
                return [self::ENGINE_PLACEHOLDER];
            }

            public function controlPanelSsoUrl(Application $application): string
            {
                throw new \LogicException('WP Cloud has no control panel.');
            }
        });

        $answer = function (string $method, string $path, array $options): Response {
            $this->calls[] = [$method, $path, $options];
            $body = $options['json'] ?? [];
            [$status, $data] = match ("{$method} {$path}") {
                'GET projects/wpsite/edge-cache' => [200, $this->edgeCacheState()],
                'PUT projects/wpsite/edge-cache' => [200, $this->edgeCacheState(enabled: (bool) $body['enabled'])],
                'POST projects/wpsite/edge-cache/purge' => [200, null],
                'PUT projects/wpsite/edge-cache/defensive-mode' => [200, $this->edgeCacheState(until: (int) $body['until'])],
                default => [404, null],
            };

            return new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($status === 404 ? ['message' => 'Not found.'] : ['data' => $data])));
        };
        $transport = new class($answer) implements EngineTransport
        {
            /** @param  Closure(string, string, array<string, mixed>): Response  $answer */
            public function __construct(private readonly Closure $answer) {}

            public function handle(string $method, string $path, array $options): Response
            {
                return ($this->answer)($method, $path, $options);
            }
        };
        $this->app->instance(EngineConnection::class, new EngineConnection(EngineConnection::DEFAULT_ID, 'https://engine.example.com/api', '1|test-token', null, null, null, $transport));
    }

    /** @return array{enabled: bool, defensive_mode: bool} */
    private function edgeCacheState(?bool $enabled = null, ?int $until = null): array
    {
        $this->edgeCache['enabled'] = $enabled ?? $this->edgeCache['enabled'];
        $this->edgeCache['until'] = $until ?? $this->edgeCache['until'];

        return ['enabled' => $this->edgeCache['enabled'], 'defensive_mode' => $this->edgeCache['until'] !== 0];
    }

    /** @return list<string> the writes the server got */
    private function writes(): array
    {
        return array_values(array_map(
            static fn (array $call): string => $call[0].' '.$call[1].' '.json_encode($call[2]['json'] ?? null),
            array_filter($this->calls, static fn (array $call): bool => $call[0] !== 'GET'),
        ));
    }

    public function test_the_page_reads_the_switches_as_the_old_panel_answered(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->onWpCloud();
        $this->edgeCache = ['enabled' => true, 'until' => 0];

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:13
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:14 (isActive, isDefensiveMode)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/edge-cache")
            ->assertOk()
            ->assertExactJson(['isActive' => true, 'isDefensiveMode' => false]);
    }

    public function test_the_cache_switch_changes_only_a_different_state_and_logs_the_old_action(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->onWpCloud();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:19
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache", ['status' => true])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/EdgeCacheView.vue:298 (a 2xx is the success alert; the body is not read)
            ->assertExactJson(['success' => true]);
        $this->assertTrue($this->edgeCache['enabled']);

        // Already on: the old panel sent nothing.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:19
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache", ['status' => true])->assertOk();
        $this->assertSame(['PUT projects/wpsite/edge-cache {"enabled":true}'], $this->writes());

        $log = ActivityLog::query()->where('action', 'user.instance.edge_cache.update')->latest('id')->firstOrFail();
        $this->assertSame($application->id, $log->application_id);
        $this->assertTrue($log->payload['Resource']);
        $this->assertSame($application->id, $log->payload['App\\Models\\Application:'.$application->id]['id']);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:19
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache", ['status' => false])->assertOk();
        $this->assertFalse($this->edgeCache['enabled']);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:19
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache", [])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-50 (the field errors in the error alert)
            ->assertJsonValidationErrors('status');
    }

    public function test_the_purge_empties_the_cache(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->onWpCloud();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:24
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/purge")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/EdgeCacheView.vue:258 (a 2xx is the success alert; the body is not read)
            ->assertExactJson(['success' => true]);

        $this->assertSame(['POST projects/wpsite/edge-cache/purge []'], $this->writes());
        $log = ActivityLog::query()->where('action', 'user.instance.edge_cache.purge')->firstOrFail();
        $this->assertArrayNotHasKey('Resource', $log->payload);
    }

    public function test_defensive_mode_runs_for_the_chosen_time_and_turns_off(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->onWpCloud();
        Carbon::setTestNow('2026-12-17 12:00:00');
        $now = Carbon::now()->getTimestamp();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:29
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/defensive-mode", ['status' => true, 'ttl' => 1800])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/EdgeCacheView.vue:329 (a 2xx is the success alert; the body is not read)
            ->assertExactJson(['success' => true]);
        $this->assertSame($now + 1800, $this->edgeCache['until']);

        // Already on: the old panel sent nothing.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:29
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/defensive-mode", ['status' => true, 'ttl' => 3600])->assertOk();
        // The CA sends the selected time when it turns the mode off too.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:29
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/defensive-mode", ['status' => false, 'ttl' => 3600])->assertOk();

        $this->assertSame([
            'PUT projects/wpsite/edge-cache/defensive-mode {"until":'.($now + 1800).'}',
            'PUT projects/wpsite/edge-cache/defensive-mode {"until":0}',
        ], $this->writes());
        $this->assertFalse(ActivityLog::query()->where('action', 'user.instance.edge_cache.defensive_mode')->latest('id')->firstOrFail()->payload['Resource']);

        // Turning it on needs the time.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:29
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/defensive-mode", ['status' => true])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-50 (the field errors in the error alert)
            ->assertJsonValidationErrors('ttl');
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:29
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/defensive-mode", ['status' => true, 'ttl' => 0])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-50 (the field errors in the error alert)
            ->assertJsonValidationErrors('ttl');
    }

    public function test_the_writes_need_the_old_privilege(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->onWpCloud();
        $this->denyPrivilege('wordpress.manage_edge_cache');

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:19
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache", ['status' => true])->assertForbidden();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:24
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/purge")->assertForbidden();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:29
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/defensive-mode", ['status' => true, 'ttl' => 1800])->assertForbidden();
        // The read stays open, as in the old panel.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:13
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/edge-cache")->assertOk();

        $this->assertSame([], $this->writes());
    }

    public function test_a_project_on_an_engine_is_refused_without_asking_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $sent = Http::recorded()->count();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:13
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-50 (the error alert shows the field errors)
        $this->actingAs($user)->getJson("/api/projects/{$application->id}/wordpress/edge-cache")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Edge Cache is available only for projects on a WP Cloud server.')
            ->assertJsonPath('errors.edge_cache.0', 'Edge Cache is available only for projects on a WP Cloud server.');
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:19
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache", ['status' => true])->assertStatus(422);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:24
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/purge")->assertStatus(422);
        // CA: src/frontend/client-area/src/views/projects/project/advanced/edge-cache/edge-cache.api.ts:29
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/wordpress/edge-cache/defensive-mode", ['status' => true, 'ttl' => 1800])->assertStatus(422);

        $this->assertSame($sent, Http::recorded()->count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'like', 'user.instance.edge_cache.%')->count());
    }
}
