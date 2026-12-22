<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A change an MCP key makes through a tool with a route of its own (an Engine
 * operation the panel runs with its own token) is in the project's Activity
 * Log as the same change on the tool's route is: `user.instance.tool` with the
 * tool's name. A read, or a write the Engine refuses, logs nothing.
 */
final class McpToolWriteActivityTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private const string WP_FAILED = 'Error: Could not update option.';

    private User $owner;

    private Application $project;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->owner = User::factory()->create();
        $this->project = $this->syncedApplication($this->owner, 'site1');
        $this->project->update(['type' => Application::TYPE_WORDPRESS]);
        $this->app['auth']->forgetGuards();
    }

    public function test_an_engine_tool_write_over_mcp_is_in_the_project_activity_log(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:158
            'engine.example.com/api/projects/site1/wp/options/hostile_opt*' => Http::response(['data' => ['value' => 'zz9']]),
        ]);

        $result = $this->toolCall('wp_option_set', ['name' => 'site1', 'option' => 'hostile_opt', 'value' => 'zz9']);

        $this->assertNotTrue($result['isError'] ?? null, (string) json_encode($result));
        $rows = ActivityLog::query()->where('application_id', $this->project->id)->get();
        $this->assertCount(1, $rows);
        $row = $rows->firstOrFail();
        $this->assertSame([ProjectToolRoutes::ACTIVITY, $this->owner->id], [$row->action, $row->user_id]);
        $this->assertSame(['tool' => 'wp_option_set'], $row->payload);
    }

    public function test_a_refused_engine_tool_write_logs_nothing(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            'engine.example.com/api/projects/site1/wp/options/hostile_opt*' => Http::response(['message' => self::WP_FAILED, 'errors' => ['engine' => [self::WP_FAILED]]], 422),
        ]);

        $result = $this->toolCall('wp_option_set', ['name' => 'site1', 'option' => 'hostile_opt', 'value' => 'zz9']);

        $this->assertTrue($result['isError'] ?? null, (string) json_encode($result));
        $this->assertSame(0, ActivityLog::query()->where('application_id', $this->project->id)->count());
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp` with a new MCP key of the owner.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $tool, array $arguments): array
    {
        $key = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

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
