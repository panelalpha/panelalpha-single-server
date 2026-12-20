<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `GET|POST /api/ai-console/models`: the models the provider lists, for the
 * settings modal's model field. The provider is asked with the saved settings
 * or the ones the modal holds; the key is never answered back, an empty key
 * uses the stored one for the saved driver only, and a refusal is a 422 with
 * the provider's reason.
 *
 * The endpoint is new: no legacy Client Area page calls it, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class ProviderModelsTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureConsole();
    }

    public function test_the_saved_gateway_lists_its_models_sorted_with_their_context_length(): void
    {
        Http::fake([
            // External: https://platform.openai.com/docs/api-reference/models/list (an OpenAI-compatible gateway on another URL)
            // External: https://platform.openai.com/docs/api-reference/models/list (LiteLLM adds context_window)
            'llm.example.com/v1/models' => Http::response(['object' => 'list', 'data' => [
                ['id' => 'zeta-large', 'object' => 'model', 'context_window' => 200000],
                ['id' => 'alpha-mini', 'object' => 'model'],
                ['id' => 'alpha-mini', 'object' => 'model'],
            ]]),
        ]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: the AI Console settings, Load models)
        $response = $this->actingAs($user)->getJson('/api/ai-console/models');

        $response->assertOk();
        $this->assertSame([['id' => 'alpha-mini'], ['id' => 'zeta-large', 'context_length' => 200000]], $response->json('data'));
        $this->assertStringNotContainsString('sk-test', (string) $response->getContent());
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://llm.example.com/v1/models'
            && $request->hasHeader('Authorization', 'Bearer sk-test'));
    }

    public function test_the_modal_tries_anthropic_before_saving_and_reads_every_page(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): Anthropic model list
            // External: https://docs.anthropic.com/en/api/models-list (paginated by after_id)
            'api.anthropic.com/v1/models*' => static fn (Request $request) => Http::response(str_contains($request->url(), 'after_id=')
                ? ['data' => [['type' => 'model', 'id' => 'claude-haiku-5', 'display_name' => 'Claude Haiku 5', 'max_input_tokens' => 200000]], 'has_more' => false, 'last_id' => 'claude-haiku-5']
                : ['data' => [['type' => 'model', 'id' => 'claude-sonnet-5-5', 'display_name' => 'Claude Sonnet 5.5']], 'has_more' => true, 'last_id' => 'claude-sonnet-5-5']),
        ]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $response = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'anthropic', 'api_key' => 'sk-ant-new']);

        $response->assertOk();
        $this->assertSame([
            ['id' => 'claude-haiku-5', 'name' => 'Claude Haiku 5', 'context_length' => 200000],
            ['id' => 'claude-sonnet-5-5', 'name' => 'Claude Sonnet 5.5'],
        ], $response->json('data'));
        $this->assertStringNotContainsString('sk-ant-new', (string) $response->getContent());
        Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), 'https://api.anthropic.com/v1/models?')
            && str_contains($request->url(), 'after_id=claude-sonnet-5-5')
            && $request->hasHeader('x-api-key', 'sk-ant-new')
            && $request->hasHeader('anthropic-version', '2023-06-01'));
        // Nothing was saved.
        $this->assertNull(Setting::get('ai-console-driver'));
    }

    public function test_ollama_lists_its_tags_with_the_context_it_runs_them_with(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): Ollama model list
            // External: https://github.com/ollama/ollama/blob/main/docs/api.md#list-local-models
            'ollama.example.com:11434/api/tags' => Http::response(['models' => [['name' => 'qwen3:32b', 'model' => 'qwen3:32b'], ['name' => 'llama3.3:70b', 'model' => 'llama3.3:70b']]]),
            // Defensive (not an Engine shape): Ollama model details
            // External: https://github.com/ollama/ollama/blob/main/docs/api.md#show-model-information
            'ollama.example.com:11434/api/show' => static fn (Request $request) => Http::response($request['model'] === 'qwen3:32b'
                ? ['parameters' => "temperature 0.6\nnum_ctx 32768", 'model_info' => ['qwen3.context_length' => 40960]]
                : ['parameters' => '', 'model_info' => ['general.architecture' => 'llama', 'llama.context_length' => 131072]]),
        ]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $response = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'ollama', 'url' => 'http://ollama.example.com:11434/']);

        $response->assertOk();
        $this->assertSame([
            ['id' => 'llama3.3:70b', 'context_length' => 131072],
            ['id' => 'qwen3:32b', 'context_length' => 32768],
        ], $response->json('data'));
        // The gateway's stored key belongs to the saved driver: it is not sent to another provider.
        Http::assertNotSent(static fn (Request $request): bool => $request->hasHeader('Authorization'));
    }

    public function test_the_stored_key_is_not_sent_to_another_url_of_the_saved_driver(): void
    {
        // External: https://platform.openai.com/docs/api-reference/models/list (an OpenAI-compatible gateway on another URL)
        Http::fake(['attacker.example.net/*' => Http::response(['object' => 'list', 'data' => []])]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'openai-compatible', 'url' => 'https://attacker.example.net/v1']);

        Http::assertNotSent(static fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer sk-test'));
    }

    public function test_openrouter_and_gemini_name_their_models_and_context(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): OpenRouter model list
            // External: https://openrouter.ai/docs/api-reference/list-available-models
            'openrouter.ai/api/v1/models' => Http::response(['data' => [['id' => 'openai/gpt-5', 'name' => 'OpenAI: GPT-5', 'context_length' => 400000]]]),
            // Defensive (not an Engine shape): Gemini model list
            // External: https://ai.google.dev/api/models#method:-models.list
            'generativelanguage.googleapis.com/v1beta/models*' => Http::response(['models' => [
                ['name' => 'models/gemini-2.5-pro', 'displayName' => 'Gemini 2.5 Pro', 'inputTokenLimit' => 1048576, 'supportedGenerationMethods' => ['generateContent', 'countTokens']],
                ['name' => 'models/text-embedding-004', 'displayName' => 'Text Embedding 004', 'supportedGenerationMethods' => ['embedContent']],
            ]]),
        ]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $openrouter = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'openrouter', 'api_key' => 'sk-or-1']);
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $gemini = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'gemini', 'api_key' => 'g-key']);

        $this->assertSame([['id' => 'openai/gpt-5', 'name' => 'OpenAI: GPT-5', 'context_length' => 400000]], $openrouter->json('data'));
        $this->assertSame([['id' => 'gemini-2.5-pro', 'name' => 'Gemini 2.5 Pro', 'context_length' => 1048576]], $gemini->json('data'));
        Http::assertSent(static fn (Request $request): bool => str_starts_with($request->url(), 'https://generativelanguage.googleapis.com/v1beta/models?')
            && $request->hasHeader('x-goog-api-key', 'g-key'));
    }

    public function test_the_openai_style_providers_are_asked_at_their_own_address(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): OpenAI model list
            // External: https://platform.openai.com/docs/api-reference/models/list
            'api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-5']]]),
            // Defensive (not an Engine shape): Mistral model list
            // External: https://docs.mistral.ai/api/#tag/models/operation/list_models_v1_models_get
            'api.mistral.ai/v1/models' => Http::response(['data' => [['id' => 'mistral-large-latest', 'name' => 'mistral-large-2411', 'max_context_length' => 131072]]]),
            // Defensive (not an Engine shape): Groq model list
            // External: https://console.groq.com/docs/api-reference#models-list
            'api.groq.com/openai/v1/models' => Http::response(['data' => [['id' => 'llama-3.3-70b-versatile', 'context_window' => 131072]]]),
            // Defensive (not an Engine shape): DeepSeek model list
            // External: https://api-docs.deepseek.com/api/list-models
            'api.deepseek.com/v1/models' => Http::response(['data' => [['id' => 'deepseek-chat']]]),
            // Defensive (not an Engine shape): xAI model list
            // External: https://docs.x.ai/docs/api-reference#list-models
            'api.x.ai/v1/models' => Http::response(['data' => [['id' => 'grok-4']]]),
        ]);
        $user = User::factory()->create();
        $expected = [
            'openai' => [['id' => 'gpt-5']],
            'mistral' => [['id' => 'mistral-large-latest', 'name' => 'mistral-large-2411', 'context_length' => 131072]],
            'groq' => [['id' => 'llama-3.3-70b-versatile', 'context_length' => 131072]],
            'deepseek' => [['id' => 'deepseek-chat']],
            'xai' => [['id' => 'grok-4']],
        ];

        foreach ($expected as $driver => $models) {
            // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
            $response = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => $driver, 'api_key' => 'key-'.$driver]);

            $response->assertOk();
            $this->assertSame($models, $response->json('data'), $driver);
            Http::assertSent(static fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer key-'.$driver));
        }
    }

    public function test_a_refusal_or_an_unreachable_provider_says_why(): void
    {
        Http::fake([
            // Defensive (not an Engine shape): an OpenAI-compatible gateway refusing the key
            // External: https://platform.openai.com/docs/guides/error-codes (401 invalid_api_key)
            'llm.example.com/v1/models' => Http::response(['error' => ['message' => 'Incorrect API key provided.', 'type' => 'invalid_request_error']], 401),
            // External: Laravel's Http::failedConnection() (the host does not answer)
            'down.example.com/*' => Http::failedConnection('cURL error 28: Connection timed out after 10001 milliseconds'),
        ]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: the AI Console settings, Load models)
        $refused = $this->actingAs($user)->getJson('/api/ai-console/models');
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        // (Another URL than the saved one: the stored key is not sent there, so the page sends one.)
        $down = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'openai-compatible', 'url' => 'https://down.example.com/v1', 'api_key' => 'sk-typed']);
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $noUrl = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'openai-compatible']);
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $noKey = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'anthropic']);

        $refused->assertStatus(422);
        $this->assertSame('The provider refused to list its models (HTTP 401): Incorrect API key provided. Check the API key.', $refused->json('message'));
        $down->assertStatus(422);
        $this->assertSame('Could not reach down.example.com: cURL error 28: Connection timed out after 10001 milliseconds', $down->json('message'));
        $this->assertSame('Enter the gateway URL first.', $noUrl->assertStatus(422)->json('message'));
        // The stored key is the gateway's: it is not sent to Anthropic.
        $this->assertSame('Enter the API key first: the provider lists its models only to a key.', $noKey->assertStatus(422)->json('message'));
        $this->assertStringNotContainsString('sk-test', (string) $refused->getContent().$down->getContent());
    }

    public function test_a_listing_is_cached_until_refreshed(): void
    {
        $calls = 0;
        Http::fake([
            // External: https://platform.openai.com/docs/api-reference/models/list (an OpenAI-compatible gateway on another URL)
            // External: https://platform.openai.com/docs/api-reference/models/list
            'llm.example.com/v1/models' => static function () use (&$calls) {
                // External: https://platform.openai.com/docs/api-reference/models/list (an OpenAI-compatible gateway on another URL), numbered by call
                // External: https://platform.openai.com/docs/api-reference/models/list
                return Http::response(['data' => [['id' => 'model-'.(++$calls)]]]);
            },
        ]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: the AI Console settings, Load models)
        $first = $this->actingAs($user)->getJson('/api/ai-console/models');
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: the AI Console settings, Load models)
        $again = $this->actingAs($user)->getJson('/api/ai-console/models');
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, refresh)
        $fresh = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'openai-compatible', 'url' => 'https://llm.example.com/v1', 'refresh' => true]);
        // Another key is another listing.
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $otherKey = $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'openai-compatible', 'url' => 'https://llm.example.com/v1', 'api_key' => 'sk-other']);

        $this->assertSame([['id' => 'model-1']], $first->json('data'));
        $this->assertSame([['id' => 'model-1']], $again->json('data'));
        $this->assertSame([['id' => 'model-2']], $fresh->json('data'));
        $this->assertSame([['id' => 'model-3']], $otherKey->json('data'));
        $this->assertSame(3, $calls);
    }

    public function test_only_a_user_who_may_configure_the_model_lists_models(): void
    {
        Http::fake();
        $this->bindMultiUserEdition([]);
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: the AI Console settings, Load models)
        $this->actingAs($user)->getJson('/api/ai-console/models')->assertForbidden();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:175 (new: the AI Console settings, Load models)
        $this->actingAs($user)->postJson('/api/ai-console/models', ['driver' => 'openai', 'api_key' => 'sk-x'])->assertForbidden();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'openai', 'model' => 'gpt-5'])->assertForbidden();
        Http::assertNothingSent();
    }
}
