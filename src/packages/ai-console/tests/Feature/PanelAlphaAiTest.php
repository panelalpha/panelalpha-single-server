<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Gateway\TextGenerationOptions;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\PanelAlphaAi\PanelAlphaAi;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Support\ConsoleConfiguration;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\Hub\HubPairing;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The free PanelAlpha AI (`driver: panelalpha`): a paired panel accepts its
 * terms and gets a LiteLLM key from the PanelAlpha Hub (`POST
 * /api/panel/v1/ai-key`, contract §12). The key is stored encrypted for that
 * pairing only, never shown, sent through the OpenAI-compatible driver with
 * the Hub's limits, renewed when the gateway refuses it, and its spent budget
 * reads as a limit message.
 *
 * The settings are new: no legacy Client Area page sends them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class PanelAlphaAiTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    private const HUB = 'https://hub.example.test';

    private const KEY = 'sk-litellm-virtual-key-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureConsole();
    }

    private function pair(string $serverId = 'srv_1'): void
    {
        app(HubPairing::class)->store($serverId, 'the-secret', self::HUB, 'Acme');
    }

    /**
     * The Hub's answer to `POST /api/panel/v1/ai-key` (contract §12).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function issued(array $overrides = []): array
    {
        return [
            'key' => self::KEY,
            'base_url' => 'https://ai.example.test/v1/',
            'models' => [
                ['id' => 'panelalpha-default', 'name' => 'PanelAlpha Default', 'context_length' => 131072, 'vision' => true],
                ['id' => 'panelalpha-fast', 'name' => 'PanelAlpha Fast', 'context_length' => 65536, 'vision' => false],
            ],
            'default_model' => 'panelalpha-default',
            'compaction_model' => 'panelalpha-fast',
            'plan' => 'free',
            'limits' => [
                'budget_usd' => 2.5, 'period' => 'month', 'resets_at' => '2026-12-01T00:00:00Z',
                'rpm' => 20, 'max_output_tokens' => 2048, 'max_steps' => 25,
            ],
            ...$overrides,
        ];
    }

    /** @param  array<string, mixed>  $body */
    private function fakeHub(array $body = [], int $status = 200): void
    {
        Http::fake([
            // Defensive (not an Engine shape): PanelAlpha Hub contract 12, POST /api/panel/v1/ai-key (src/packages/hub/docs/hub-connect-contract.md)
            // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
            'hub.example.test/api/panel/v1/ai-key' => Http::response($body === [] ? self::issued() : $body, $status),
            // Defensive (not an Engine shape): PanelAlpha Hub contract 12, POST /api/panel/v1/ai-key/usage (src/packages/hub/docs/hub-connect-contract.md)
            // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
            'hub.example.test/api/panel/v1/ai-key/usage' => Http::response(['spent_usd' => 0.4213, 'budget_usd' => 2.5, 'resets_at' => '2026-12-01T00:00:00Z']),
        ]);
    }

    /** @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> */
    private function saveFree(User $user, array $body = ['accept_terms' => true])
    {
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console, PanelAlpha AI)
        return $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'panelalpha', ...$body]);
    }

    public function test_the_page_offers_the_free_ai_first_and_says_the_panel_is_not_paired(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: Settings > AI Console)
        $response = $this->actingAs($user)->getJson('/api/ai-console');

        // CA reads: src/frontend/client-area/src/views/account/settings/SettingsView.vue:428 (new: Settings > AI Console)
        $response->assertOk()
            ->assertJsonPath('data.drivers.0', 'panelalpha')
            ->assertJsonPath('data.panelalpha.available', true)
            ->assertJsonPath('data.panelalpha.paired', false)
            ->assertJsonPath('data.panelalpha.terms_accepted', false)
            ->assertJsonPath('data.panelalpha.terms_version', PanelAlphaAi::TERMS_VERSION);
    }

    public function test_an_unpaired_panel_cannot_choose_it(): void
    {
        Http::fake();

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console, PanelAlpha AI)
        $this->saveFree(User::factory()->create())->assertStatus(409)->assertJsonPath('error', 'hub_not_connected');

        Http::assertNothingSent();
        $this->assertNull(Setting::get('ai-console-driver'));
    }

    public function test_the_terms_come_first_then_the_hub_issues_the_key_which_is_stored_encrypted_and_never_shown(): void
    {
        $user = User::factory()->create();
        $this->pair();
        $this->fakeHub();
        Setting::set('ai-console-api-key', 'sk-own');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console, PanelAlpha AI)
        $this->saveFree($user, [])->assertStatus(409)->assertJsonPath('error', 'terms_not_accepted');
        Http::assertNothingSent();

        $response = $this->saveFree($user);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:17 (new: Settings > AI Console, PanelAlpha AI)
        $response->assertOk()
            ->assertJsonPath('data.provider.driver', 'panelalpha')
            ->assertJsonPath('data.provider.model', 'panelalpha-default')
            ->assertJsonPath('data.provider.url', 'https://ai.example.test/v1')
            ->assertJsonPath('data.provider.has_key', true)
            ->assertJsonPath('data.provider.configured', true)
            ->assertJsonPath('data.panelalpha.terms_accepted', true)
            ->assertJsonPath('data.panelalpha.plan', 'free')
            ->assertJsonPath('data.panelalpha.limits.budget_usd', 2.5)
            ->assertJsonPath('data.panelalpha.limits.resets_at', '2026-12-01T00:00:00Z')
            ->assertJsonPath('data.panelalpha.models.1.id', 'panelalpha-fast');
        $this->assertStringNotContainsString(self::KEY, (string) $response->getContent());

        Http::assertSent(fn (Request $request): bool => $request->url() === self::HUB.'/api/panel/v1/ai-key'
            && $request->body() === '{"rotate":false}'
            && $request->hasHeader('X-Signature'));
        $raw = (string) DB::table('settings')->where('name', PanelAlphaAi::KEY_SETTING)->value('value');
        $this->assertStringStartsWith(Setting::ENCRYPTED_PREFIX, $raw);
        $this->assertStringNotContainsString(self::KEY, $raw);
        $this->assertStringNotContainsString('srv_1', (string) Setting::get(PanelAlphaAi::KEY_SETTING));
        // The own provider's key stays for a switch back.
        $this->assertSame('sk-own', Setting::get('ai-console-api-key'));
    }

    public function test_the_turn_goes_to_the_hubs_gateway_with_its_key_and_limits(): void
    {
        config(['ai-console.max_steps' => 100, 'ai-console.max_tokens' => 0]);
        $this->pair();
        $this->fakeHub();
        $this->saveFree(User::factory()->create(), ['accept_terms' => true, 'model' => 'panelalpha-fast'])->assertOk();

        $provider = app(ConsoleProvider::class);
        $config = $provider->providerConfig();

        $this->assertSame('openai-compatible', $config['driver']);
        $this->assertSame(self::KEY, $config['key']);
        $this->assertSame('https://ai.example.test/v1', $config['url']);
        $this->assertSame(['default' => 'panelalpha-fast', 'cheapest' => 'panelalpha-fast', 'smartest' => 'panelalpha-fast'], $config['models']['text']);
        $this->assertSame(['include_usage' => true], $config['stream_options']);
        $this->assertSame(65536, $provider->contextWindow());

        $options = TextGenerationOptions::forAgent(new ConsoleAgent(new ConsoleConversation));
        $this->assertSame(25, $options->maxSteps);
        $this->assertSame(2048, $options->maxTokens);

        // The operator's own caps win when lower.
        config(['ai-console.max_steps' => 10, 'ai-console.max_tokens' => 1000]);
        $options = TextGenerationOptions::forAgent(new ConsoleAgent(new ConsoleConversation));
        $this->assertSame(10, $options->maxSteps);
        $this->assertSame(1000, $options->maxTokens);
    }

    public function test_without_hub_limits_the_free_ai_has_its_own_caps_and_an_own_key_has_none(): void
    {
        config(['ai-console.max_steps' => 100, 'ai-console.max_tokens' => 0]);
        $this->assertNull(app(ConsoleProvider::class)->maxTokens());
        $this->assertSame(100, app(ConsoleProvider::class)->maxSteps());

        $this->pair();
        // Defensive (not an Engine shape): PanelAlpha Hub contract 12, an answer without limits
        // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
        $this->fakeHub(['key' => self::KEY, 'base_url' => 'https://ai.example.test/v1', 'models' => [['id' => 'm1']]]);
        $this->saveFree(User::factory()->create())->assertOk();

        $provider = app(ConsoleProvider::class);
        $this->assertSame('m1', $provider->model());
        $this->assertSame(ConsoleProvider::FREE_MAX_TOKENS, $provider->maxTokens());
        $this->assertSame(ConsoleProvider::FREE_MAX_STEPS, $provider->maxSteps());
    }

    public function test_a_model_the_hub_does_not_offer_is_refused(): void
    {
        $this->pair();
        $this->fakeHub();

        $response = $this->saveFree(User::factory()->create(), ['accept_terms' => true, 'model' => 'openai/gpt-5']);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console, PanelAlpha AI)
        $response->assertStatus(422)->assertJsonValidationErrors('model');
        $this->assertNull(Setting::get('ai-console-driver'));
    }

    public function test_the_models_are_the_hubs_list_not_the_gateways(): void
    {
        $user = User::factory()->create();
        $this->pair();
        $this->fakeHub();
        app(PanelAlphaAi::class)->acceptTerms();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: Settings > AI Console, PanelAlpha AI)
        $response = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'panelalpha']);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:463 (new: Settings > AI Console, PanelAlpha AI)
        $response->assertOk()->assertJsonPath('data.0.id', 'panelalpha-default')->assertJsonCount(2, 'data');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'ai.example.test'));
    }

    public function test_an_account_the_hub_refuses_gets_the_hubs_reason(): void
    {
        $this->pair();
        // Defensive (not an Engine shape): PanelAlpha Hub contract 12, 403 not_eligible with the Hub's reason
        // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
        $this->fakeHub(['error' => 'not_eligible', 'message' => 'Verify your PanelAlpha email address first.'], 403);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console, PanelAlpha AI)
        $this->saveFree(User::factory()->create())->assertStatus(403)
            ->assertJsonPath('error', 'not_eligible')
            ->assertJsonPath('message', 'Verify your PanelAlpha email address first.');
        $this->assertNull(Setting::get(PanelAlphaAi::KEY_SETTING));
    }

    public function test_an_unusable_answer_is_not_stored(): void
    {
        $this->pair();
        // Defensive (not an Engine shape): PanelAlpha Hub contract 12, a gateway URL that is not https is refused
        // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
        $this->fakeHub(self::issued(['base_url' => 'http://ai.example.test/v1']));

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console, PanelAlpha AI)
        $this->saveFree(User::factory()->create())->assertStatus(503)->assertJsonPath('error', 'ai_unavailable');
        $this->assertNull(Setting::get(PanelAlphaAi::KEY_SETTING));
    }

    public function test_a_hub_401_forgets_the_pairing_and_the_key(): void
    {
        $this->pair();
        Http::fake([
            // Defensive (not an Engine shape): PanelAlpha Hub contract 12, POST /api/panel/v1/ai-key answers in turn
            // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
            'hub.example.test/*' => Http::sequence()
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, the issued key
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->push(self::issued())
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, a 401 means the Hub no longer knows this server
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->push(['error' => 'unknown_server'], 401),
        ]);
        $this->saveFree(User::factory()->create())->assertOk();

        $this->expectExceptionMessage('Connect this panel to PanelAlpha');
        try {
            app(PanelAlphaAi::class)->fetch();
        } finally {
            $this->assertFalse(app(HubPairing::class)->isPaired());
            $this->assertNull(Setting::get(PanelAlphaAi::KEY_SETTING));
        }
    }

    public function test_a_key_is_not_used_once_the_panel_is_disconnected_or_paired_with_another_account(): void
    {
        $this->pair();
        $this->fakeHub();
        $this->saveFree(User::factory()->create())->assertOk();

        app(HubPairing::class)->forget();
        $this->assertNull(app(ConsoleProvider::class)->key());
        $this->assertFalse(app(ConsoleProvider::class)->configured());

        $this->pair('srv_2');
        $this->assertNull(app(PanelAlphaAi::class)->stored());
        $this->assertSame('', app(ConsoleProvider::class)->providerConfig()['key']);
        // The stale key is gone from the settings.
        $this->assertNull(Setting::get(PanelAlphaAi::KEY_SETTING));
    }

    public function test_a_turn_refused_for_the_key_asks_the_hub_for_a_new_one(): void
    {
        $this->pair();
        $this->fakeHub();
        $this->saveFree(User::factory()->create())->assertOk();
        // Defensive (not an Engine shape): LiteLLM answers an unknown virtual key with 401
        $refused = new Response(new PsrResponse(401, ['Content-Type' => 'application/json'], '{"error":{"message":"Authentication Error, Invalid proxy server token passed.","type":"auth_error"}}'));

        $message = ConsoleTurns::errorMessage(new InvalidApiKeyException('ai-console', $refused));
        app(PanelAlphaAi::class)->refused();

        $this->assertSame('PanelAlpha AI refused the key. A new key is fetched with your next message.', $message);
        $this->assertNull(app(ConsoleProvider::class)->key());

        app(PanelAlphaAi::class)->ensure();

        Http::assertSent(fn (Request $request): bool => $request->url() === self::HUB.'/api/panel/v1/ai-key' && $request->body() === '{"rotate":true}');
        $this->assertSame(self::KEY, app(ConsoleProvider::class)->key());
    }

    public function test_a_day_old_key_is_renewed_and_kept_while_the_hub_is_down(): void
    {
        $this->travelTo('2026-11-20 12:00:00');
        $this->pair();
        Http::fake([
            // Defensive (not an Engine shape): PanelAlpha Hub contract 12, POST /api/panel/v1/ai-key answers in turn
            // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
            'hub.example.test/*' => Http::sequence()
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, the issued key
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->push(self::issued())
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, the Hub not answering at all on the daily refresh
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->pushFailedConnection('cURL error 7'),
        ]);
        $this->saveFree(User::factory()->create())->assertOk();
        $this->assertSame(self::KEY, app(PanelAlphaAi::class)->ensure()->key);
        Http::assertSentCount(1);

        $this->travel(2)->days();
        $kept = app(PanelAlphaAi::class)->ensure();

        $this->assertSame(self::KEY, $kept->key);
        Http::assertSentCount(2);
    }

    public function test_the_hub_rotates_the_key_every_half_hour_and_an_expired_key_is_never_sent(): void
    {
        $this->travelTo('2026-11-20 12:00:00');
        $this->pair();
        $first = self::issued(['refresh_at' => '2026-11-20T12:30:00Z', 'expires_at' => '2026-11-20T13:00:00Z']);
        $second = self::issued(['key' => 'sk-litellm-virtual-key-2', 'refresh_at' => '2026-11-20T13:00:00Z', 'expires_at' => '2026-11-20T13:30:00Z']);
        Http::fake([
            // Defensive (not an Engine shape): PanelAlpha Hub contract 12, POST /api/panel/v1/ai-key answers in turn
            // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
            'hub.example.test/*' => Http::sequence()
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, the key issued at 12:00 (refresh 12:30, expires 13:00)
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->push($first)
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, the next key once the first is due
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->push($second)
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, the Hub not answering at the next refresh
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->pushFailedConnection('cURL error 7')
                // Defensive (not an Engine shape): PanelAlpha Hub contract 12, the Hub still not answering once the key expired
                // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
                ->pushFailedConnection('cURL error 7'),
        ]);
        $this->saveFree(User::factory()->create())->assertOk();

        // Before its refresh time the stored key is used without a Hub call.
        $this->travelTo('2026-11-20 12:29:00');
        app(ConsoleProvider::class)->apply();
        $this->assertSame(self::KEY, config('ai.providers.ai-console.key'));
        Http::assertSentCount(1);

        // Past it, the worker's apply() asks the Hub for the next key.
        $this->travelTo('2026-11-20 12:31:00');
        app(ConsoleProvider::class)->apply();
        $this->assertSame('sk-litellm-virtual-key-2', config('ai.providers.ai-console.key'));
        Http::assertSentCount(2);

        // A due key outlives a Hub that is down until it expires, then it is not sent.
        $this->travelTo('2026-11-20 13:05:00');
        $this->assertSame('sk-litellm-virtual-key-2', app(PanelAlphaAi::class)->ensure()->key);
        $this->travelTo('2026-11-20 13:31:00');
        app(ConsoleProvider::class)->apply();
        $this->assertSame('', config('ai.providers.ai-console.key'));
    }

    public function test_a_spent_budget_names_the_reset_date_and_the_ways_on(): void
    {
        $this->pair();
        $this->fakeHub();
        $this->saveFree(User::factory()->create())->assertOk();
        // Defensive (not an Engine shape): LiteLLM's budget_exceeded answer (HTTP 400)
        $spent = new Response(new PsrResponse(400, ['Content-Type' => 'application/json'], '{"error":{"message":"Budget has been exceeded! Current cost: 2.51, Max budget: 2.5","type":"budget_exceeded","param":null,"code":"400"}}'));

        $message = ConsoleTurns::errorMessage(new RequestException($spent));

        $this->assertSame('The free PanelAlpha AI limit for this period is used up. It renews on Dec 1, 2026. Upgrade PanelAlpha for a larger limit, or use your own model provider in AI Console settings.', $message);
        $this->assertSame('PanelAlpha AI allows 20 requests a minute. Wait a moment, then retry.', ConsoleTurns::errorMessage(new RateLimitedException('429')));
    }

    public function test_a_budget_on_an_own_gateway_key_says_so_without_the_free_ai(): void
    {
        // Defensive (not an Engine shape): LiteLLM's budget_exceeded answer to an operator's own gateway key
        $spent = new Response(new PsrResponse(400, ['Content-Type' => 'application/json'], '{"error":{"message":"Budget has been exceeded!","type":"budget_exceeded"}}'));

        $this->assertSame("The model gateway refused the request: the API key's budget is used up.", ConsoleTurns::errorMessage(new RequestException($spent)));
        // Not the free limit: no code, nothing to upgrade.
        $this->assertNull(ConsoleTurns::errorCode(new RequestException($spent)));
    }

    public function test_a_spent_limit_fails_the_turn_with_its_code_and_the_upgrade(): void
    {
        $user = User::factory()->create();
        $this->spyBroadcasts();
        Queue::fake();
        $this->pair();
        $this->fakeHub();
        $this->saveFree($user)->assertOk();
        $state = app(Conversations::class)->create($user);
        $invocationId = app(Conversations::class)->send($user, $state, 'List my projects');
        // Defensive (not an Engine shape): LiteLLM's budget_exceeded answer (HTTP 400)
        $spent = new Response(new PsrResponse(400, ['Content-Type' => 'application/json'], '{"error":{"message":"Budget has been exceeded!","type":"budget_exceeded"}}'));

        app(ConsoleTurns::class)->failed($state->id, $user->id, $invocationId, 'List my projects', [], new RequestException($spent));

        $state->refresh();
        $message = 'The free PanelAlpha AI limit for this period is used up. It renews on Dec 1, 2026. Upgrade PanelAlpha for a larger limit, or use your own model provider in AI Console settings.';
        $this->assertSame([ConsoleConversation::STATUS_FAILED, $message, ConsoleTurns::LIMIT_REACHED], [$state->status, $state->last_error, $state->last_error_code]);
        $finished = $this->consoleEvents($state->id, 'turn_finished')[0] ?? [];
        $this->assertSame(
            ['failed', $message, ConsoleTurns::LIMIT_REACHED, true],
            [$finished['status'] ?? null, $finished['error'] ?? null, $finished['error_code'] ?? null, $finished['upgrade'] ?? null],
        );

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread's failed turn)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id);
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleThread.vue:186 (new: the AI Console thread's failed turn)
        $detail->assertOk()->assertJsonPath('data.error', $message)->assertJsonPath('data.error_code', ConsoleTurns::LIMIT_REACHED)->assertJsonPath('data.upgrade', true);

        // A demo panel refuses the upgrade link: the same turn offers none.
        config(['client-area.demo_mode' => true]);
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread's failed turn)
        $demo = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id);
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console-live.ts:59 (new: the AI Console thread's failed turn)
        $demo->assertOk()->assertJsonPath('data.error_code', ConsoleTurns::LIMIT_REACHED)->assertJsonPath('data.upgrade', false);
        config(['client-area.demo_mode' => false]);

        // The next turn starts without the last one's error.
        app(Conversations::class)->send($user, $state->refresh(), 'Try again');
        $this->assertSame([null, null], [$state->refresh()->last_error, $state->last_error_code]);
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $queued = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id);
        // CA reads: src/frontend/client-area/src/views/ai-console/AiConsoleThread.vue:186 (new: the AI Console thread)
        $queued->assertOk()->assertJsonPath('data.error', null)->assertJsonPath('data.error_code', null)->assertJsonPath('data.upgrade', false);
    }

    public function test_a_spent_limit_on_a_paid_plan_offers_the_own_provider_not_the_upgrade(): void
    {
        $this->pair();
        // Defensive (not an Engine shape): PanelAlpha Hub contract 12, a key on the paid plan
        // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
        $this->fakeHub(self::issued(['plan' => 'paid']));
        $this->saveFree(User::factory()->create())->assertOk();
        // Defensive (not an Engine shape): LiteLLM's budget_exceeded answer (HTTP 400)
        $spent = new RequestException(new Response(new PsrResponse(400, ['Content-Type' => 'application/json'], '{"error":{"message":"Budget has been exceeded!","type":"budget_exceeded"}}')));

        $this->assertSame('The free PanelAlpha AI limit for this period is used up. It renews on Dec 1, 2026. Until then, use your own model provider in AI Console settings.', ConsoleTurns::errorMessage($spent));
        $this->assertSame(ConsoleTurns::LIMIT_REACHED, ConsoleTurns::errorCode($spent));
        $this->assertFalse(ConsoleTurns::upgradeOffered(ConsoleTurns::LIMIT_REACHED));
    }

    public function test_the_usage_is_the_hubs_answer_kept_a_minute(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:194 (new: Settings > AI Console, PanelAlpha AI usage)
        $unpaired = $this->actingAs($user)->getJson('/api/ai-console/panelalpha/usage');
        // CA reads: src/frontend/client-area/src/views/account/settings/SettingsView.vue:826 (new: Settings > AI Console, PanelAlpha AI usage)
        $unpaired->assertStatus(409)->assertJsonPath('error', 'hub_not_connected');

        $this->pair();
        $this->fakeHub();
        foreach ([1, 2] as $ignored) {
            // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:194 (new: Settings > AI Console, PanelAlpha AI usage)
            $response = $this->actingAs($user)->getJson('/api/ai-console/panelalpha/usage');
            // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/ai-console-settings.ts:128 (new: Settings > AI Console, PanelAlpha AI usage)
            $response->assertOk()->assertExactJson(['data' => ['spent_usd' => 0.4213, 'budget_usd' => 2.5, 'resets_at' => '2026-12-01T00:00:00Z']]);
        }

        Http::assertSentCount(1);
    }

    public function test_a_turn_needs_the_key_before_it_is_queued(): void
    {
        $user = User::factory()->create();
        $this->pair();
        app(PanelAlphaAi::class)->acceptTerms();
        Setting::set('ai-console-driver', 'panelalpha');
        // Defensive (not an Engine shape): PanelAlpha Hub contract 12, 403 not_eligible with the Hub's reason
        // External: PanelAlpha Hub contract 12 (src/packages/hub/docs/hub-connect-contract.md)
        $this->fakeHub(['error' => 'not_eligible', 'message' => 'One free AI budget per account.'], 403);

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: AI Console page)
        $response = $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'List my projects']);

        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.store.ts:147 (new: AI Console page)
        $response->assertStatus(403)->assertJsonPath('message', 'One free AI budget per account.');
    }

    public function test_a_demo_panel_neither_asks_the_hub_nor_sends_a_stored_key(): void
    {
        $user = User::factory()->create();
        $this->pair();
        $this->fakeHub();
        $this->saveFree($user)->assertOk();
        Http::assertSentCount(1);

        config(['client-area.demo_mode' => true]);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console, PanelAlpha AI)
        $this->saveFree($user)->assertForbidden()
            ->assertJsonPath('error', 'demo_mode')
            ->assertJsonPath('message', DemoMode::message());
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: Settings > AI Console, PanelAlpha AI models)
        $models = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'panelalpha']);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:510 (new: Settings > AI Console, PanelAlpha AI models)
        $models->assertForbidden()->assertJsonPath('error', 'demo_mode');
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:194 (new: Settings > AI Console, PanelAlpha AI usage)
        $usage = $this->actingAs($user)->getJson('/api/ai-console/panelalpha/usage');
        // CA reads: src/frontend/client-area/src/views/account/settings/SettingsView.vue:826 (new: Settings > AI Console, PanelAlpha AI usage)
        $usage->assertForbidden()->assertJsonPath('error', 'demo_mode');
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: AI Console page)
        $turn = $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'List my projects']);
        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.store.ts:147 (new: AI Console page)
        $turn->assertForbidden()->assertJsonPath('message', DemoMode::message());

        $this->assertNull(app(ConsoleProvider::class)->key());
        $this->assertSame('', app(ConsoleProvider::class)->providerConfig()['key']);
        Http::assertSentCount(1);
    }

    public function test_a_single_server_paid_panel_sets_it_in_the_admin_area_and_its_clients_see_no_spend(): void
    {
        $client = User::factory()->create();
        $this->bindMultiUserEdition([]);
        $this->pair();
        $this->fakeHub();

        // A client sets no model and reads no spend: both are the operator's.
        // CA reads: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console, single-user only)
        $this->saveFree($client)->assertForbidden();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:194 (new: Settings > AI Console, PanelAlpha AI usage)
        $usage = $this->actingAs($client)->getJson('/api/ai-console/panelalpha/usage');
        // CA reads: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:194 (new: Settings > AI Console, single-user only)
        $usage->assertForbidden();
        Http::assertNothingSent();

        // The Admin Area's page sends the same request to the shared configuration.
        app(ConsoleConfiguration::class)->update(HttpRequest::create('/', 'PUT', ['enabled' => true, 'driver' => 'panelalpha', 'accept_terms' => true]), withSwitch: true);
        $this->assertSame('panelalpha', Setting::get('ai-console-driver'));
        $this->assertSame('true', Setting::get('ai-console-enabled'));
        $this->assertSame(self::KEY, app(ConsoleProvider::class)->key());
        $this->assertSame('panelalpha', app(ConsoleConfiguration::class)->state()['drivers'][0]);

        // Defensive (not an Engine shape): LiteLLM's budget_exceeded answer (HTTP 400)
        $spent = new Response(new PsrResponse(400, ['Content-Type' => 'application/json'], '{"error":{"message":"Budget has been exceeded!","type":"budget_exceeded"}}'));
        $this->assertSame(
            "The free PanelAlpha AI limit for this period is used up. It renews on Dec 1, 2026. Ask the panel's administrator for another model provider.",
            ConsoleTurns::errorMessage(new RequestException($spent)),
        );
        // The client is told the limit (the code) but offered no upgrade: the administrator chooses the model.
        $this->assertSame(ConsoleTurns::LIMIT_REACHED, ConsoleTurns::errorCode(new RequestException($spent)));
        $this->assertFalse(ConsoleTurns::upgradeOffered(ConsoleTurns::LIMIT_REACHED));
    }

    public function test_a_refused_save_changes_nothing_else(): void
    {
        $this->bindMultiUserEdition([]);
        Http::fake();

        try {
            app(ConsoleConfiguration::class)->update(HttpRequest::create('/', 'PUT', ['enabled' => true, 'driver' => 'panelalpha', 'accept_terms' => true]), withSwitch: true);
            $this->fail('An unpaired panel saved PanelAlpha AI.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
        }

        $this->assertNull(Setting::get('ai-console-driver'));
        $this->assertNull(Setting::get('ai-console-enabled'));
        Http::assertNothingSent();
    }

    public function test_a_multi_server_panel_has_no_hub_integration_so_no_free_ai(): void
    {
        $this->bindMultiUserEdition([]);
        $this->app->instance(PlanFeatures::class, new class implements PlanFeatures
        {
            public function plan(): string
            {
                return 'multi-server';
            }

            public function has(string $feature): bool
            {
                return $feature === PlanFeature::MULTI_SERVER;
            }
        });
        // A pairing kept from before is not used.
        $this->pair();
        app(PanelAlphaAi::class)->acceptTerms();
        Setting::set('ai-console-driver', 'panelalpha');
        Http::fake();

        $state = app(ConsoleConfiguration::class)->state();

        $this->assertNotContains('panelalpha', $state['drivers']);
        $this->assertFalse($state['panelalpha']['available']);
        $this->assertNull(app(ConsoleProvider::class)->driver());
        $this->assertFalse(app(ConsoleProvider::class)->configured());
        Http::assertNothingSent();
    }
}
