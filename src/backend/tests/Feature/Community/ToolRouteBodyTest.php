<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A tool's own Client Area route passes its JSON body to the tool as sent,
 * as an MCP call does, untouched by the global TrimStrings and
 * ConvertEmptyStringsToNull middleware: an empty "Replace with" removes the
 * text, and the edge spaces of a search are kept.
 */
final class ToolRouteBodyTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
    }

    public function test_an_empty_replacement_and_edge_spaces_reach_the_engine_as_sent(): void
    {
        // Engine: core/app/Http/Controllers/User/Wp/WpSearchReplaceController.php:68 -> WpSearchReplaceController::run, {data: {search, replacement, message}}
        Http::fake(['engine.example.com/api/projects/site1/wp/search-replace' => Http::response(['data' => [
            'search' => ' hunt792 ', 'replacement' => '', 'message' => 'Success: 2 replacements to be made.',
        ]])]);

        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:51 (new: Search and replace in the new CA's entities/wordpress/wp-tools.api.ts:51, "Replace with" left empty)
        $this->actingAs($this->owner)->postJson('/api/projects/1/wp/search-replace', ['search' => ' hunt792 ', 'replacement' => '', 'args' => ['--dry-run']])
            ->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects/site1/wp/search-replace'
            && $request->data() === ['search' => ' hunt792 ', 'replacement' => '', 'args' => ['--dry-run']]);
    }

    public function test_a_missing_replacement_is_still_refused_before_the_engine(): void
    {
        // CA: src/frontend/client-area/src/entities/wordpress/wp-tools.api.ts:51 (new: a REST client that leaves `replacement` out)
        $response = $this->actingAs($this->owner)->postJson('/api/projects/1/wp/search-replace', ['search' => 'hunt792'])
            ->assertStatus(422);

        $this->assertStringContainsString('Pass `replacement`', (string) $response->json('message'));
        Http::assertNothingSent();
    }
}
