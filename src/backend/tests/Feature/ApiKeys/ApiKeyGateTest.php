<?php

namespace Tests\Feature\ApiKeys;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ApiKeys\Gate\KeyCall;
use PanelAlpha\ApiKeys\Gate\KeyPolicies;
use PanelAlpha\ApiKeys\Gate\KeyPolicy;
use PanelAlpha\ApiKeys\Gate\RouteCall;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The key kit's gate on its own, with a policy of a test owner model and
 * routes of a test API, nothing of the panel's: the same gate the Client
 * Area's keys pass, and the Engine's could.
 */
final class ApiKeyGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        GateTestPolicy::$recorded = [];
        GateTestPolicy::$refuse = null;
        app(KeyPolicies::class)->register(GateTestOwner::class, GateTestPolicy::class);

        Route::middleware(['api', 'auth'])->prefix('api/gate-test')->group(static function (): void {
            Route::get('/projects/{project}', static fn (Request $request): array => ['user' => Auth::id(), 'key' => $request->user()?->currentAccessToken()?->getKey()])->name('gate-test.project');
            Route::post('/things', static fn (): array => ['made' => true])->name('gate-test.things');
            Route::get('/free', static fn (): array => ['free' => true])->name('gate-test.free');
            Route::get('/hidden', static fn (): array => ['hidden' => true])->name('hidden.route');
            Route::get('/describe', static fn (): array => ['described' => true])->defaults(ApiKeyGate::EVERY_KEY, true)->name('gate-test.describe');
        });
    }

    public function test_a_key_signs_its_owner_in_for_the_call_only(): void
    {
        [$owner, $plain] = $this->key(Abilities::build([Abilities::API]));

        $this->send('GET', '/api/gate-test/projects/alice', $plain)->assertOk()->assertExactJson(['user' => $owner->id, 'key' => 1]);
        $this->getJson('/api/gate-test/projects/alice')->assertUnauthorized();
        $this->assertSame([['GET /gate-test/projects/{project}', 'alice', 200, null]], GateTestPolicy::$recorded);
    }

    public function test_a_bearer_that_is_no_key_or_of_an_owner_without_a_policy_signs_nobody_in(): void
    {
        $this->send('GET', '/api/gate-test/projects/alice', '1|made-up')->assertUnauthorized();
        $stranger = GateTestStranger::query()->create(['name' => 'Stranger', 'email' => 'stranger@example.com', 'password' => 'x']);
        $plain = app(ApiKeys::class)->issue($stranger, 'k', Abilities::build([Abilities::API]))['plainText'];

        $this->send('GET', '/api/gate-test/projects/alice', $plain)->assertUnauthorized();
        $this->assertSame([], GateTestPolicy::$recorded);
    }

    public function test_the_gate_holds_a_key_to_what_it_was_given(): void
    {
        [, $limited] = $this->key(Abilities::build([Abilities::API], ['GET /gate-test/projects/{project}'], null, ['alice']));
        [, $mcp] = $this->key(Abilities::build([Abilities::MCP]));
        [, $open] = $this->key(Abilities::build([Abilities::API]));

        $this->send('GET', '/api/gate-test/projects/alice', $limited)->assertOk();
        $this->assertSame('This key may not reach that project.', $this->send('GET', '/api/gate-test/projects/bob', $limited)->assertForbidden()->json('message'));
        $this->assertSame('This key may not call POST /gate-test/things.', $this->send('POST', '/api/gate-test/things', $limited)->assertForbidden()->json('message'));
        $this->assertSame(ApiKeyGate::NOT_REST, $this->send('GET', '/api/gate-test/projects/alice', $mcp)->assertForbidden()->json('message'));
        $this->assertSame(ApiKeyGate::NOT_OFFERED, $this->send('GET', '/api/gate-test/hidden', $open)->assertForbidden()->json('message'));

        GateTestPolicy::$refuse = 'The application says no.';
        $this->assertSame('The application says no.', $this->send('GET', '/api/gate-test/projects/alice', $open)->assertForbidden()->json('message'));

        $this->assertSame([200, 403, 403, 403, 403, 403], array_column(GateTestPolicy::$recorded, 2));
    }

    public function test_a_key_limited_to_some_projects_calls_an_operation_on_none_only_when_the_policy_lets_it(): void
    {
        [, $limited] = $this->key(Abilities::build([Abilities::API], null, null, ['alice']));

        $this->send('GET', '/api/gate-test/free', $limited)->assertOk();
        $this->assertStringStartsWith('This key is limited to some projects', (string) $this->send('POST', '/api/gate-test/things', $limited)->assertForbidden()->json('message'));
    }

    public function test_a_route_open_to_every_key_skips_the_keys_operation_and_project_limits_only(): void
    {
        [, $limited] = $this->key(Abilities::build([Abilities::API], ['POST /gate-test/things'], null, ['alice']));
        [, $mcp] = $this->key(Abilities::build([Abilities::MCP]));

        $this->send('GET', '/api/gate-test/describe', $limited)->assertOk()->assertExactJson(['described' => true]);
        $this->assertSame(ApiKeyGate::NOT_REST, $this->send('GET', '/api/gate-test/describe', $mcp)->assertForbidden()->json('message'));
        GateTestPolicy::$refuse = 'The application says no.';
        $this->assertSame('The application says no.', $this->send('GET', '/api/gate-test/describe', $limited)->assertForbidden()->json('message'));
    }

    public function test_a_revoked_or_expired_key_and_an_address_outside_its_list_are_refused(): void
    {
        [, $plain, $key] = $this->key(Abilities::build([Abilities::API]));

        $key->forceFill(['allowed_ips' => [TestNetwork::public(1)]])->save();
        $this->assertSame(ApiKeyGate::IP_REFUSED, $this->send('GET', '/api/gate-test/free', $plain)->assertForbidden()->json('message'));
        $this->send('GET', '/api/gate-test/free', $plain, TestNetwork::public(1))->assertOk();

        app(ApiKeys::class)->revoke($key);
        $this->assertSame(ApiKeyGate::REVOKED, $this->send('GET', '/api/gate-test/free', $plain, TestNetwork::public(1))->assertUnauthorized()->json('message'));
        $key->forceFill(['revoked_at' => null, 'expires_at' => now()->subMinute()])->save();
        $this->send('GET', '/api/gate-test/free', $plain, TestNetwork::public(1))->assertUnauthorized();
    }

    public function test_a_key_past_its_calls_a_minute_is_refused_with_429_and_retry_after(): void
    {
        [, $plain] = $this->key(Abilities::build([Abilities::API]));
        [, $other] = $this->key(Abilities::build([Abilities::API]));

        $first = $this->send('GET', '/api/gate-test/free', $plain)->assertOk();
        $this->assertSame((string) ApiKeyGate::PER_KEY_PER_MINUTE, $first->headers->get('X-RateLimit-Limit'));
        $this->assertSame((string) (ApiKeyGate::PER_KEY_PER_MINUTE - 1), $first->headers->get('X-RateLimit-Remaining'));
        for ($call = 2; $call <= ApiKeyGate::PER_KEY_PER_MINUTE; $call++) {
            $this->send('GET', '/api/gate-test/free', $plain)->assertOk();
        }

        $refused = $this->send('GET', '/api/gate-test/free', $plain)->assertStatus(429);
        $this->assertSame(ApiKeyGate::TOO_MANY, $refused->json('message'));
        $this->assertGreaterThanOrEqual(1, (int) $refused->headers->get('Retry-After'));
        $this->assertSame('0', $refused->headers->get('X-RateLimit-Remaining'));
        $this->assertSame([429, ApiKeyGate::TOO_MANY], array_slice(end(GateTestPolicy::$recorded) ?: [], 2));
        // Another key from the same address has its own bucket.
        $this->send('GET', '/api/gate-test/free', $other)->assertOk();

        $this->travel(61)->seconds();
        $this->send('GET', '/api/gate-test/free', $plain)->assertOk();
    }

    public function test_an_address_past_its_calls_a_minute_is_refused_whichever_key_it_uses(): void
    {
        $keys = [];
        for ($i = 0; $i < 3; $i++) {
            $keys[] = $this->key(Abilities::build([Abilities::API]))[1];
        }
        for ($call = 0; $call < ApiKeyGate::PER_IP_PER_MINUTE; $call++) {
            $this->send('GET', '/api/gate-test/free', $keys[$call % 3])->assertOk();
        }

        $this->send('GET', '/api/gate-test/free', $keys[0])->assertStatus(429)->assertHeader('Retry-After')
            // The address's limit, not the key's 120 (the key has used only a third of its own).
            ->assertHeader('X-RateLimit-Limit', (string) ApiKeyGate::PER_IP_PER_MINUTE)
            ->assertHeader('X-RateLimit-Remaining', '0');
        // A key that has made no call yet is refused on its first one, with the address's limit.
        $fresh = $this->key(Abilities::build([Abilities::API]))[1];
        $this->send('GET', '/api/gate-test/free', $fresh)->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', (string) ApiKeyGate::PER_IP_PER_MINUTE);
        // Another address is not held to it.
        $this->send('GET', '/api/gate-test/free', $keys[1], TestNetwork::public(1))->assertOk();
    }

    public function test_a_route_called_in_process_passes_the_gate_as_it_was_checked_where_it_came_in(): void
    {
        [$owner] = $this->key(Abilities::build([Abilities::API], ['GET /gate-test/free']));

        $response = app(RouteCall::class)->call('web', $owner, 'POST', '/api/gate-test/things', [], []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['made' => true], RouteCall::data($response));
        $this->assertSame([], GateTestPolicy::$recorded);
    }

    /**
     * @return array{0: GateTestOwner, 1: string, 2: \PanelAlpha\ApiKeys\ApiKey}
     */
    private function key(Abilities $abilities): array
    {
        $owner = GateTestOwner::query()->firstOrCreate(['email' => 'owner@example.com'], ['name' => 'Owner', 'password' => 'x']);
        $issued = app(ApiKeys::class)->issue($owner, 'test', $abilities);

        return [$owner, $issued['plainText'], $issued['key']];
    }

    /**
     * @return \Illuminate\Testing\TestResponse<Response>
     */
    private function send(string $method, string $uri, string $plain, ?string $ip = null): \Illuminate\Testing\TestResponse
    {
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip ?? TestNetwork::LOOPBACK])->json($method, $uri, [], ['Authorization' => 'Bearer '.$plain]);
    }
}

/** A key owner of the test API: the users table, another model. */
final class GateTestOwner extends User
{
    protected $table = 'users';

    public function getMorphClass(): string
    {
        return self::class;
    }
}

/** The test API's policy: offers its own routes, records every call. */
final class GateTestPolicy implements KeyPolicy
{
    /** @var list<array{0: string, 1: string|null, 2: int, 3: string|null}> */
    public static array $recorded = [];

    public static ?string $refuse = null;

    public function guard(): string
    {
        return 'web';
    }

    public function isMcpDoor(Request $request): bool
    {
        return false;
    }

    public function reaches(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof RoutingRoute && str_starts_with((string) $route->getName(), 'gate-test.');
    }

    public function projectOf(Request $request, Model $owner): ?string
    {
        $route = $request->route();
        $project = $route instanceof RoutingRoute ? $route->parameter('project') : null;

        return is_string($project) ? $project : null;
    }

    public function projectFree(string $operation): bool
    {
        return $operation === 'GET /gate-test/free';
    }

    public function refusal(Request $request, KeyCall $call): ?string
    {
        return self::$refuse;
    }

    public function record(Request $request, KeyCall $call, ?Response $response, int $status, ?string $refusal, int $durationMs): void
    {
        self::$recorded[] = [$call->operation, $call->project, $status, $refusal];
    }
}

/** A key owner no policy is registered for. */
final class GateTestStranger extends Model
{
    protected $table = 'users';

    protected $guarded = [];

    public function getMorphClass(): string
    {
        return self::class;
    }
}
