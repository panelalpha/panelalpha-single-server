<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\BackupCreateTool;
use PanelAlpha\ClientArea\UserApi\Tools\WpAutoUpdateSetTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The WordPress MCP tools take and describe what their REST routes take:
 * a search term with a slash, the backup `note`, and the core auto-update
 * values as the panel maps them (1 every release, 2 minor releases only).
 */
final class McpWordPressToolArgumentsTest extends TestCase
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
        $this->owner = User::factory()->create();
        $this->syncedApplication($this->owner, 'wpsite')->update(['type' => Application::TYPE_WORDPRESS]);
        $this->app['auth']->forgetGuards();
    }

    public function test_plugin_and_theme_search_take_a_term_with_a_slash(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:136
            'engine.example.com/api/projects/wpsite/wp/plugins/search*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:136
            'engine.example.com/api/projects/wpsite/wp/themes/search*' => Http::response(['data' => []]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        foreach (['wp_plugin_search' => '/wp/plugins/search', 'wp_theme_search' => '/wp/themes/search'] as $tool => $path) {
            $result = $this->toolCall($tool, ['name' => 'wpsite', 'term' => 'seo/security 100%?#']);

            $this->assertNotTrue($result['isError'] ?? false, $tool.': '.json_encode($result));
            Http::assertSent(fn (Request $request): bool => str_contains($request->url(), $path)
                && ($request->data()['term'] ?? null) === 'seo/security 100%?#');
        }
    }

    public function test_backup_create_declares_the_note_its_description_names(): void
    {
        $properties = BackupCreateTool::definition()['inputSchema']['properties'];

        $this->assertArrayHasKey('note', $properties);
        $this->assertArrayHasKey('backupNote', $properties);
    }

    public function test_the_core_auto_update_description_matches_the_panel_mapping(): void
    {
        $description = (string) WpAutoUpdateSetTool::definition()['inputSchema']['properties']['auto_update']['description'];

        $this->assertMatchesRegularExpression('/1 all versions/', $description);
        $this->assertMatchesRegularExpression('/2 minor versions only/', $description);
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp` with an MCP key of the owner.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $tool, array $arguments): array
    {
        $key = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, $tool, null, null)['plain_text_token'];
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }
}
