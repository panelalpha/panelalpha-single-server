<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\Tools\Engine\BackupGetTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `backup_get` answers the backup and its store's name without the store's
 * `container.location`, the operator's directory on the server.
 */
final class BackupGetStoreLocationTest extends TestCase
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
        app(McpToolCatalogue::class)->register(BackupGetTool::class);
    }

    public function test_the_backup_answer_has_no_store_location(): void
    {
        // Engine: core/app/Http/Controllers/User/BackupController.php:146 -> show(), BackupResource with its container
        Http::fake(['engine.example.com/api/projects/site1/backups/192*' => Http::response(['data' => [
            'id' => 192,
            'username' => 'site1',
            'container' => ['id' => 1, 'name' => 'Local', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/local', 'default' => true],
        ]])]);

        $result = $this->toolCall('backup_get', ['name' => 'site1', 'id' => 192]);

        $this->assertFalse($result['isError'] ?? false);
        $text = $this->text($result);
        $this->assertStringNotContainsString('/opt/panelalpha/backups/local', $text);
        $this->assertStringContainsString('Local', $text);
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp` with an MCP key of the owner.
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

    /**
     * @param  array<string, mixed>  $result
     */
    private function text(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }
}
