<?php

namespace Tests\AiConsole\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\AiConsole\Compaction\ConversationCompactor;
use PanelAlpha\AiConsole\Conversations;
use Tests\TestCase;

/**
 * The model's context window and the compaction threshold are panel settings
 * like the model (`ai-console-context-window`, `ai-console-compaction-threshold`),
 * read before the env (`AI_CONSOLE_CONTEXT_WINDOW`): a single-user panel sets
 * them on the page, any panel with `settings:set`. Compaction and the context
 * ring use the value in effect.
 *
 * The settings are new: no legacy Client Area page sends them, so the CA
 * citations name Connect AI, the page the console sits next to.
 */
final class ContextWindowTest extends TestCase
{
    use AiConsoleFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureConsole();
        config(['ai-console.compaction.context_window' => 128000, 'ai-console.compaction.threshold' => 0.75]);
        Queue::fake();
    }

    public function test_the_page_sets_the_context_window_and_the_threshold_compaction_uses(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $state->forceFill(['context_tokens' => 50000])->save();

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $response = $this->actingAs($user)->putJson('/api/ai-console/settings', [
            'driver' => 'openai-compatible', 'model' => 'test-model', 'url' => 'https://llm.example.com/v1',
            'context_window' => 200000, 'compaction_threshold' => 0.5,
        ]);

        $response->assertOk();
        $this->assertSame(['enabled' => true, 'context_window' => 200000, 'threshold' => 0.5, 'compact_at' => 100000], $response->json('data.compaction'));
        $this->assertSame(200000, $response->json('data.provider.context_window'));
        $this->assertSame('200000', Setting::get('ai-console-context-window'));
        $this->assertSame(100000, ConversationCompactor::limit());
        $this->assertFalse(ConversationCompactor::due(99999));
        $this->assertTrue(ConversationCompactor::due(100000));

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console context ring)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id)->assertOk();
        $this->assertSame(['window' => 200000, 'compact_at' => 100000, 'percent' => 25], array_intersect_key((array) $detail->json('data.context'), ['window' => 0, 'compact_at' => 0, 'percent' => 0]));
    }

    public function test_an_empty_value_goes_back_to_the_servers_default_and_an_absent_one_keeps_it(): void
    {
        $user = User::factory()->create();
        Setting::set('ai-console-context-window', '64000');
        $body = ['driver' => 'openai-compatible', 'model' => 'test-model', 'url' => 'https://llm.example.com/v1'];

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $kept = $this->actingAs($user)->putJson('/api/ai-console/settings', $body)->assertOk();
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $cleared = $this->actingAs($user)->putJson('/api/ai-console/settings', [...$body, 'context_window' => null, 'compaction_threshold' => null])->assertOk();

        $this->assertSame(64000, $kept->json('data.compaction.context_window'));
        $this->assertSame(128000, $cleared->json('data.compaction.context_window'));
        $this->assertNull($cleared->json('data.provider.context_window'));
        $this->assertSame(96000, $cleared->json('data.compaction.compact_at'));
        $this->assertNull(Setting::get('ai-console-context-window'));
    }

    public function test_a_window_out_of_range_is_refused(): void
    {
        $user = User::factory()->create();
        $body = ['driver' => 'openai-compatible', 'model' => 'test-model', 'url' => 'https://llm.example.com/v1'];

        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $this->actingAs($user)->putJson('/api/ai-console/settings', [...$body, 'context_window' => 1000])->assertStatus(422);
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $this->actingAs($user)->putJson('/api/ai-console/settings', [...$body, 'context_window' => 3000000])->assertStatus(422);
        // CA: src/frontend/client-area/src/entities/ai-console/ai-console-settings.api.ts:168 (new: the AI Console settings)
        $this->actingAs($user)->putJson('/api/ai-console/settings', [...$body, 'compaction_threshold' => 0.99])->assertStatus(422);
        $this->assertNull(Setting::get('ai-console-context-window'));
    }

    public function test_any_panel_sets_it_from_the_server_and_a_bad_value_falls_back(): void
    {
        $this->artisan('settings:set', ['name' => 'ai-console-context-window', 'value' => '32768'])->assertSuccessful();
        $this->artisan('settings:set', ['name' => 'ai-console-compaction-threshold', 'value' => '0.6'])->assertSuccessful();

        $this->assertSame(32768, ConversationCompactor::window());
        $this->assertSame(19660, ConversationCompactor::limit());

        // A value the console does not accept (not a number, too small) leaves the env in effect.
        Setting::set('ai-console-context-window', 'lots');
        $this->assertSame(128000, ConversationCompactor::window());
        Setting::set('ai-console-context-window', '512');
        $this->assertSame(128000, ConversationCompactor::window());
    }
}
