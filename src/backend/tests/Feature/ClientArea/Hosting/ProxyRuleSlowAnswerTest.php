<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A proxy-rule write the Engine took and answered after the panel's 30 s call
 * timeout is looked for in its rule list: shown, it succeeded (a retry would
 * duplicate it); never shown, the 503 stays.
 */
class ProxyRuleSlowAnswerTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const array RULE = ['id' => 11, 'username' => 'site1', 'transport' => 'tcp', 'listen_ip' => '*', 'listen_port' => 22222, 'server_name' => null, 'upstream_protocol' => null, 'upstream_host' => 'site1', 'upstream_port' => 80, 'enabled' => true, 'is_generated' => false];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => ['template' => 'dind']]),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        return Application::query()->where('engine_username', 'site1')->firstOrFail();
    }

    /** The Engine took the call and did not answer in time (cURL 28 after connecting). */
    private static function answeredTooSlowly(HttpRequest $request): RejectedPromise
    {
        return new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Psr7Request($request->method(), $request->url()), null, ['errno' => 28, 'connect_time' => 0.002, 'primary_ip' => TestNetwork::PRIVATE_10]));
    }

    /**
     * @param  list<list<array<string, mixed>>>  $lists  what each look at the rule list answers, the last one repeated
     */
    private function fakeSlowWrite(string $method, array $lists): void
    {
        $looks = 0;
        Http::fake(function (HttpRequest $request) use ($method, $lists, &$looks) {
            if ($request->method() === $method) {
                return self::answeredTooSlowly($request);
            }
            if (str_ends_with($request->url(), '/api/proxy-rules/11')) {
                // Engine: core/app/Http/Controllers/User/ProxyRuleController.php:67 -> proxy-rules show
                return Http::response(['data' => self::RULE]);
            }
            $list = $lists[min($looks, count($lists) - 1)];
            $looks++;

            // Engine: core/app/Http/Controllers/User/ProxyRuleController.php:41 -> proxy-rules index
            return Http::response(['data' => $list]);
        });
    }

    public function test_a_create_the_engine_finished_after_the_timeout_succeeds(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        // The rule lands on the second look.
        $this->fakeSlowWrite('POST', [[], [self::RULE]]);

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
        $this->actingAs($user)
            ->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', [
                'transport' => 'tcp',
                'listen_port' => 22222,
                'upstream_host' => 'site1',
                'upstream_port' => 80,
            ])
            ->assertCreated()
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
            ->assertJsonPath('success', true);
    }

    public function test_a_create_the_list_never_shows_keeps_the_timeout_answer(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        // Another project's rule on the port is not this create.
        $this->fakeSlowWrite('POST', [[['username' => 'other'] + self::RULE]]);

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
        $this->actingAs($user)
            ->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', [
                'transport' => 'tcp',
                'listen_port' => 22222,
                'upstream_host' => 'site1',
                'upstream_port' => 80,
            ])
            ->assertStatus(503);
    }

    public function test_an_update_the_engine_finished_after_the_timeout_succeeds(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        $this->fakeSlowWrite('PUT', [[self::RULE], [['upstream_port' => 8080] + self::RULE]]);

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:132
        $this->actingAs($user)
            ->putJson('/api/services/'.VirtualService::ID.'/proxy-rules/11', [
                'upstream_host' => 'site1',
                'upstream_port' => 8080,
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:132
            ->assertJsonPath('success', true);
    }

    public function test_a_delete_the_engine_finished_after_the_timeout_succeeds(): void
    {
        $user = User::factory()->create();
        $this->application($user);
        $this->fakeSlowWrite('DELETE', [[self::RULE], []]);

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:137
        $this->actingAs($user)
            ->deleteJson('/api/services/'.VirtualService::ID.'/proxy-rules/11')
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:137
            ->assertJsonPath('success', true);
    }
}
