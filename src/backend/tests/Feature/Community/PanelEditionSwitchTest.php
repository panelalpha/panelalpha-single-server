<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Closure;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ApiKeys\Abilities;
use PanelAlpha\ApiKeys\ApiKeys;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Settings\PanelEditionSwitch;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\Community\Mcp\Tools\PanelEditionGetTool;
use PanelAlpha\Community\Mcp\Tools\PanelEditionSwitchTool;
use PanelAlpha\EngineClient\Contracts\EngineTransport;
use PanelAlpha\EngineClient\EngineConnection;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The owner switches the Community image to a paid edition through the
 * Engine that runs the panel (`/api/community/panel-edition`). The Engine is
 * a fake client: no switch ever reaches a real one.
 */
final class PanelEditionSwitchTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private const string ORIGIN = 'http://'.TestNetwork::LOOPBACK.':9080';

    private const string ROUTE = '/api/community/panel-edition';

    private const array QUEUED = [
        'status' => 'queued',
        'edition' => 'single-server-pro',
        'image' => 'ghcr.io/panelalpha/single-server-pro:v2.0.0',
        'previous_image' => 'ghcr.io/panelalpha/single-server-community:v2.0.0',
        'run_id' => '20261214-120000-ab12',
    ];

    private const array RUN = [
        'status' => 'running',
        'edition' => 'single-server-pro',
        'image' => 'ghcr.io/panelalpha/single-server-pro:v2.0.0',
        'previous_image' => 'ghcr.io/panelalpha/single-server-community:v2.0.0',
        'run_id' => '20261214-120000-ab12',
        'started_at' => '2026-12-14T12:00:01Z',
        'finished_at' => null,
        'reason' => null,
    ];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, array{0: int, 1: array<string, mixed>}> "METHOD path" => [status, body] */
    private array $answers = [];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['app.url' => self::ORIGIN, 'client-area.self_project' => 'panel']);
        $this->owner = User::factory()->create();
        $this->answers = [
            'PUT system/panel-edition' => [202, ['data' => self::QUEUED]],
            'GET system/panel-edition' => [200, ['data' => self::RUN]],
        ];
        $this->fakeEngine();
    }

    public function test_a_guest_gets_401_and_the_engine_is_not_asked(): void
    {
        $this->guest()->getJson(self::ROUTE)->assertUnauthorized();
        $this->guest()->postJson(self::ROUTE, ['edition' => 'single-server-pro'])->assertUnauthorized();

        $this->assertSame([], $this->calls);
    }

    public function test_it_is_a_404_outside_single_user_mode(): void
    {
        $this->bindMultiUserEdition([]);

        $this->owner()->getJson(self::ROUTE)->assertNotFound();
        $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro'])->assertNotFound();
        $this->assertSame([], $this->calls);
    }

    public function test_the_status_names_the_community_edition_its_targets_and_the_engines_last_run(): void
    {
        $answer = $this->owner()->getJson(self::ROUTE)->assertOk();

        $this->assertSame([
            'edition' => 'single-server-community',
            'targets' => ['single-server-pro', 'single-server-business'],
            'available' => true,
            'reason' => null,
            'message' => null,
            'run' => self::RUN,
        ], $answer->json());
        $this->assertSame([['GET', 'system/panel-edition']], $this->engineCalls());
    }

    public function test_a_switch_to_pro_or_business_is_queued_and_the_engines_answer_passed_through(): void
    {
        foreach (['single-server-pro', 'single-server-business'] as $edition) {
            $this->calls = [];

            $answer = $this->owner()->postJson(self::ROUTE, ['edition' => $edition]);

            $this->assertSame(HttpResponse::HTTP_ACCEPTED, $answer->status());
            $this->assertSame(self::QUEUED, $answer->json());
            $this->assertSame([['PUT', 'system/panel-edition', ['edition' => $edition]]], $this->engineCalls(withBody: true));
        }
    }

    public function test_an_engine_answer_without_the_data_envelope_is_passed_through_as_well(): void
    {
        $this->answers['PUT system/panel-edition'] = [202, self::QUEUED];

        $this->assertSame(self::QUEUED, $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro'])->assertStatus(202)->json());
    }

    public function test_only_a_paid_single_server_edition_above_community_is_a_target(): void
    {
        foreach ([null, '', 'multi-server-business', ['single-server-pro']] as $edition) {
            $answer = $this->owner()->postJson(self::ROUTE, $edition === null ? [] : ['edition' => $edition]);

            $this->assertSame(422, $answer->status(), (string) json_encode($edition));
            $this->assertArrayHasKey('edition', (array) $answer->json('errors'));
        }

        $same = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-community']);
        $this->assertSame(422, $same->status());
        $this->assertSame([], $this->calls);
    }

    public function test_the_targets_follow_the_running_edition(): void
    {
        $this->assertSame(['single-server-pro', 'single-server-business'], PanelEditionSwitch::targets('single-server-community'));
        $this->assertSame(['single-server-business'], PanelEditionSwitch::targets('single-server-pro'));
        $this->assertSame([], PanelEditionSwitch::targets('single-server-business'));
        $this->assertSame(['single-server-business'], PanelEditionSwitch::targets('single'));
        $this->assertSame([], PanelEditionSwitch::targets('multi-server-business'));
        $this->assertSame([], PanelEditionSwitch::targets('multi'));
    }

    public function test_a_panel_that_is_no_engine_project_gets_409_with_the_manual_way(): void
    {
        config(['client-area.self_project' => null]);
        $this->answers['GET tokens/current'] = [200, ['data' => ['token_id' => 3, 'project' => null, 'system' => false]]];

        $switch = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro']);
        $status = $this->owner()->getJson(self::ROUTE)->assertOk();

        $this->assertSame(409, $switch->status());
        $this->assertSame(['code' => 'not_on_engine', 'message' => PanelEditionSwitch::NOT_ON_ENGINE], $switch->json());
        $this->assertFalse($status->json('available'));
        $this->assertSame('not_on_engine', $status->json('reason'));
        $this->assertNull($status->json('run'));
        $this->assertSame([], $this->engineCalls());
    }

    public function test_a_panel_without_an_engine_gets_409_not_on_engine(): void
    {
        $this->app->offsetUnset(EngineConnection::class);

        $answer = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro']);

        $this->assertSame(409, $answer->status());
        $this->assertSame('not_on_engine', $answer->json('code'));
    }

    public function test_an_engine_without_the_route_is_engine_too_old(): void
    {
        $this->answers['PUT system/panel-edition'] = [404, ['message' => 'The route api/system/panel-edition could not be found.']];
        $this->answers['GET system/panel-edition'] = [404, ['message' => 'The route api/system/panel-edition could not be found.']];

        $switch = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro']);
        $status = $this->owner()->getJson(self::ROUTE)->assertOk();

        $this->assertSame(409, $switch->status());
        $this->assertSame(['code' => 'engine_too_old', 'message' => PanelEditionSwitch::ENGINE_TOO_OLD], $switch->json());
        $this->assertFalse($status->json('available'));
        $this->assertSame('engine_too_old', $status->json('reason'));
    }

    public function test_an_engine_409_is_passed_through_with_its_code_and_message(): void
    {
        foreach (['already_on_edition' => 'The panel already runs single-server-pro.', 'panel_edition_busy' => 'An Engine update or another switch is running.'] as $code => $message) {
            $this->answers['PUT system/panel-edition'] = [409, ['message' => $message, 'code' => $code]];

            $answer = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro']);

            $this->assertSame(409, $answer->status());
            $this->assertSame(['code' => $code, 'message' => $message], $answer->json());
        }
    }

    public function test_an_engine_422_is_passed_through_with_its_errors(): void
    {
        $this->answers['PUT system/panel-edition'] = [422, ['message' => 'The edition is not offered.', 'code' => 'edition_not_allowed', 'errors' => ['edition' => ['The edition is not offered.']]]];

        $answer = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-business']);

        $this->assertSame(422, $answer->status());
        $this->assertSame([
            'code' => 'edition_not_allowed',
            'message' => 'The edition is not offered.',
            'errors' => ['edition' => ['The edition is not offered.']],
        ], $answer->json());
    }

    public function test_an_engine_that_refuses_the_panels_token_is_engine_refused(): void
    {
        $this->answers['PUT system/panel-edition'] = [403, ['message' => 'This token may not switch the panel.']];

        $answer = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro']);

        $this->assertSame(409, $answer->status());
        $this->assertSame('engine_refused', $answer->json('code'));
    }

    public function test_an_engine_server_error_is_a_502(): void
    {
        $this->answers['PUT system/panel-edition'] = [500, ['message' => 'Server Error']];

        $answer = $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro']);

        $this->assertSame(502, $answer->status());
        $this->assertSame(['code' => 'engine_failed', 'message' => PanelEditionSwitch::ENGINE_FAILED], $answer->json());
    }

    public function test_the_owners_rest_key_switches_the_edition(): void
    {
        $plain = app(ApiKeys::class)->issue($this->owner, 'CI', Abilities::build([Abilities::API]))['plainText'];

        $answer = $this->withKey($plain)->postJson(self::ROUTE, ['edition' => 'single-server-business']);

        $this->assertSame(202, $answer->status(), (string) $answer->getContent());
        $this->assertSame(self::QUEUED, $answer->json());
        $this->assertSame([['PUT', 'system/panel-edition', ['edition' => 'single-server-business']]], $this->engineCalls(withBody: true));
    }

    public function test_the_mcp_tools_read_and_switch_through_the_routes(): void
    {
        $token = UserApiToken::query()->findOrFail(app(ApiKeys::class)->issue($this->owner, 'Claude', Abilities::build([Abilities::MCP]))['key']->id);

        $read = app(PanelEditionGetTool::class)->answer(new McpToolCall($this->owner, $token, []));
        $switch = app(PanelEditionSwitchTool::class)->answer(new McpToolCall($this->owner, $token, ['edition' => 'single-server-pro']));

        $this->assertSame('single-server-community', $read->data['edition']);
        $this->assertSame(self::RUN, $read->data['run']);
        $this->assertSame(self::QUEUED, $switch->data);
    }

    public function test_a_demo_panel_refuses_the_switch_before_the_engine(): void
    {
        config(['client-area.demo_mode' => true]);

        $this->assertSame(403, $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro'])->status());
        $this->assertSame([], $this->engineCalls());
    }

    public function test_the_switch_is_limited_to_five_a_minute(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(202, $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro'])->status());
        }

        $this->assertSame(429, $this->owner()->postJson(self::ROUTE, ['edition' => 'single-server-pro'])->status());
        $this->assertCount(5, $this->engineCalls());
    }

    private function owner(): static
    {
        return $this->actingAs($this->owner)->withHeader('Origin', self::ORIGIN);
    }

    private function guest(): static
    {
        return $this->withHeader('Origin', self::ORIGIN);
    }

    private function withKey(string $plain): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$plain);
    }

    /**
     * The calls to the switch routes, without the self-project lookup.
     *
     * @return list<array<int, mixed>>
     */
    private function engineCalls(bool $withBody = false): array
    {
        $calls = array_values(array_filter($this->calls, static fn (array $call): bool => $call[1] === 'system/panel-edition'));

        return array_map(static fn (array $call): array => $withBody ? [$call[0], $call[1], $call[2]['json'] ?? []] : [$call[0], $call[1]], $calls);
    }

    /**
     * The panel's Engine connection with a transport that answers what the
     * test set; any other call is a 404, as on an Engine without the route.
     */
    private function fakeEngine(): void
    {
        $answer = function (string $method, string $path, array $options): Response {
            $this->calls[] = [$method, $path, $options];
            [$status, $body] = $this->answers[$method.' '.$path] ?? [404, ['message' => 'Not found.']];

            return new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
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
        $this->app->instance(EngineConnection::class, new EngineConnection(EngineConnection::DEFAULT_ID, 'https://engine.test', '1|panel-token', null, null, null, $transport));
    }
}
