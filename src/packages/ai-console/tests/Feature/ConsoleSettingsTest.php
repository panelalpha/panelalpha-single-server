<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\AiConsole\Support\ConsoleConfiguration;
use PanelAlpha\AiConsole\Vision\Vision;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The model settings of Settings > AI Console (`GET /api/ai-console`,
 * `PUT /api/ai-console/settings`): the page asks for the provider, the API
 * key, the base URL (required where the driver needs one), the model, the
 * context window and whether the model sees screenshots.
 *
 * The settings are new: no legacy Client Area page sends them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class ConsoleSettingsTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureConsole();
        config(['ai-console.vision' => true]);
    }

    public function test_the_state_tells_the_page_which_drivers_need_a_url_or_no_key_and_whether_the_model_sees_images(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:163 (new: Settings > AI Console)
        $response = $this->actingAs($user)->getJson('/api/ai-console');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/ai-console-settings.ts:72 (new: Settings > AI Console)
        $response->assertOk()
            ->assertJsonPath('data.url_required', ['openai-compatible', 'ollama', 'azure'])
            ->assertJsonPath('data.keyless', ['ollama'])
            ->assertJsonPath('data.vision', true);
    }

    public function test_the_page_turns_the_screenshots_off_and_on_and_an_absent_value_keeps_it(): void
    {
        $user = User::factory()->create();
        $body = ['driver' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'api_key' => 'sk-ant'];

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $off = $this->actingAs($user)->putJson('/api/ai-console/settings', [...$body, 'vision' => false]);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:288 (new: Settings > AI Console)
        $off->assertOk()->assertJsonPath('data.vision', false);
        $this->assertSame('false', Setting::get(Vision::SETTING));
        $this->assertFalse(app(Vision::class)->enabled());

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $kept = $this->actingAs($user)->putJson('/api/ai-console/settings', $body);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:288 (new: Settings > AI Console)
        $kept->assertOk()->assertJsonPath('data.vision', false);

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $on = $this->actingAs($user)->putJson('/api/ai-console/settings', [...$body, 'vision' => true]);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:288 (new: Settings > AI Console)
        $on->assertOk()->assertJsonPath('data.vision', true);
        $this->assertSame('true', Setting::get(Vision::SETTING));

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $invalid = $this->actingAs($user)->putJson('/api/ai-console/settings', [...$body, 'vision' => 'maybe']);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console)
        $invalid->assertStatus(422)->assertJsonValidationErrors('vision');
    }

    public function test_a_driver_that_needs_a_url_is_refused_without_one(): void
    {
        $user = User::factory()->create();

        foreach (['openai-compatible', 'ollama', 'azure'] as $driver) {
            // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
            $refused = $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => $driver, 'model' => 'm', 'url' => '']);
            // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:620 (new: Settings > AI Console)
            $refused->assertStatus(422)->assertJsonValidationErrors('url');
        }

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $ollama = $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'ollama', 'model' => 'qwen3', 'url' => 'http://ollama:11434']);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/ai-console-settings.ts:81 (new: Settings > AI Console)
        $ollama->assertOk()->assertJsonPath('data.provider.url', 'http://ollama:11434')->assertJsonPath('data.provider.configured', true);

        // The others take it as an override; without it the stored one goes.
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'openai', 'model' => 'gpt-5', 'url' => '', 'api_key' => 'sk-o'])->assertOk();
        $this->assertNull(Setting::get('ai-console-url'));
    }

    public function test_an_empty_key_keeps_the_saved_one(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'api_key' => 'sk-ant-1'])->assertOk();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $response = $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'anthropic', 'model' => 'claude-opus-5', 'api_key' => '']);

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:167 (new: Settings > AI Console)
        $response->assertOk()->assertJsonPath('data.provider.model', 'claude-opus-5')->assertJsonPath('data.provider.has_key', true);
        $this->assertSame('sk-ant-1', Setting::get('ai-console-api-key'));
        $this->assertStringNotContainsString('sk-ant-1', (string) $response->getContent());
    }

    public function test_an_empty_key_is_not_kept_for_another_provider_or_url(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'openai-compatible', 'model' => 'm', 'url' => 'https://llm.example.com/v1', 'api_key' => 'sk-1'])->assertOk();

        // The same provider and URL keep the key.
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'openai-compatible', 'model' => 'm2', 'url' => 'https://llm.example.com/v1/', 'api_key' => ''])->assertOk();
        $this->assertSame('sk-1', Setting::get('ai-console-api-key'));

        // Another URL: the key the admin entered for the old one is dropped, never sent there.
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'openai-compatible', 'model' => 'm2', 'url' => 'https://other.example.net/v1', 'api_key' => ''])
            ->assertOk();
        $this->assertNull(Setting::get('ai-console-api-key'));

        // Another provider: the same.
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'anthropic', 'model' => 'claude-opus-5', 'api_key' => 'sk-ant-1'])->assertOk();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: Settings > AI Console)
        $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'openai', 'model' => 'gpt-5', 'api_key' => ''])->assertOk();
        $this->assertNull(Setting::get('ai-console-api-key'));
    }

    public function test_remove_key_deletes_the_saved_key_and_keeps_the_other_settings(): void
    {
        $user = User::factory()->create();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:170 (new: Settings > AI Console)
        $saved = $this->actingAs($user)->putJson('/api/ai-console/settings', ['driver' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'api_key' => 'sk-ant-1']);
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:468 (new: Settings > AI Console, Remove key)
        $saved->assertOk()->assertJsonPath('data.provider.has_saved_key', true);

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: Settings > AI Console, Remove key)
        $removed = $this->actingAs($user)->deleteJson('/api/ai-console/settings/key');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:468 (new: Settings > AI Console, Remove key)
        $removed->assertOk()
            ->assertJsonPath('data.provider.has_saved_key', false)
            ->assertJsonPath('data.provider.driver', 'anthropic')
            ->assertJsonPath('data.provider.model', 'claude-sonnet-5-5');
        $this->assertNull(Setting::get('ai-console-api-key'));
        $this->assertNull(Setting::get(ConsoleConfiguration::KEY_SCOPE_SETTING));
        $this->assertSame('claude-sonnet-5-5', Setting::get('ai-console-model'));
    }

    public function test_the_saved_key_can_be_removed_while_the_free_panelalpha_ai_is_chosen(): void
    {
        Setting::set('ai-console-driver', 'panelalpha');
        Setting::set('ai-console-api-key', 'sk-old-own');
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:165 (new: Settings > AI Console)
        $state = $this->actingAs($user)->getJson('/api/ai-console');
        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:468 (new: Settings > AI Console, Remove key)
        $state->assertOk()->assertJsonPath('data.provider.has_saved_key', true);

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: Settings > AI Console, Remove key)
        $removed = $this->actingAs($user)->deleteJson('/api/ai-console/settings/key');

        // CA reads: src/frontend/client-area/src/views/account/settings/ai-console/AiConsoleSettings.vue:468 (new: Settings > AI Console, Remove key)
        $removed->assertOk()->assertJsonPath('data.provider.has_saved_key', false)->assertJsonPath('data.provider.driver', 'panelalpha');
        $this->assertNull(Setting::get('ai-console-api-key'));
    }

    public function test_remove_key_is_the_server_administrators_on_a_multi_user_panel(): void
    {
        Setting::set('ai-console-api-key', 'sk-ant-1');
        $this->bindMultiUserEdition([]);

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:176 (new: Settings > AI Console, Remove key)
        $this->actingAs(User::factory()->create())->deleteJson('/api/ai-console/settings/key')->assertForbidden();

        $this->assertSame('sk-ant-1', Setting::get('ai-console-api-key'));
    }
}
