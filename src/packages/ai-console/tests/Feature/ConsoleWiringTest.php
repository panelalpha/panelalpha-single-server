<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\AiConsole\AiConsoleServiceProvider;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\ConsoleSwitch;
use Tests\TestCase;

/**
 * What the package adds to the host while it is installed, through the host's
 * own seams, so the host names none of it: the `/home` flag the Client Area
 * gates the tab and the page on (read from the package's config), the model
 * API key kept encrypted at rest (`PanelSettings::encryptAtRest()`) and
 * Reverb's publish size for the console's stream.
 */
final class ConsoleWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_turns_the_console_on_unless_the_env_turns_it_off(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:21 (new: the AI Console tab's flag)
        $this->actingAs($user)->getJson('/api/home')->assertOk()->assertJsonPath('app.ai_console', true);

        config(['ai-console.enabled' => false]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:21 (new: the AI Console tab's flag)
        $this->actingAs($user)->getJson('/api/home')->assertOk()->assertJsonPath('app.ai_console', false);
        // No turn runs while it is off.
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console composer)
        $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'List my projects'])->assertNotFound();
    }

    public function test_the_panels_switch_wins_over_the_env(): void
    {
        $user = User::factory()->create();
        Setting::set(ConsoleSwitch::SETTING, 'false');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:21 (new: the AI Console tab's flag)
        $this->actingAs($user)->getJson('/api/home')->assertOk()->assertJsonPath('app.ai_console', false);
        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:240 (new: the AI Console composer)
        $this->actingAs($user)->postJson('/api/ai-console/conversations', ['message' => 'List my projects'])->assertNotFound();

        config(['ai-console.enabled' => false]);
        Setting::set(ConsoleSwitch::SETTING, 'true');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:21 (new: the AI Console tab's flag)
        $this->actingAs($user)->getJson('/api/home')->assertOk()->assertJsonPath('app.ai_console', true);
    }

    public function test_the_model_api_key_is_a_secret_setting_of_the_host(): void
    {
        $this->assertTrue(Setting::isSecret(ConsoleProvider::SETTINGS['key']));

        Setting::set(ConsoleProvider::SETTINGS['key'], 'sk-console-secret');

        $this->assertStringStartsWith(Setting::ENCRYPTED_PREFIX, (string) Setting::query()->where('name', ConsoleProvider::SETTINGS['key'])->value('value'));
        $this->assertSame('sk-console-secret', Setting::get(ConsoleProvider::SETTINGS['key']));
    }

    public function test_reverb_takes_the_consoles_stream(): void
    {
        $this->assertGreaterThanOrEqual(AiConsoleServiceProvider::REVERB_MAX_REQUEST_SIZE, config('reverb.servers.reverb.max_request_size'));
    }
}
