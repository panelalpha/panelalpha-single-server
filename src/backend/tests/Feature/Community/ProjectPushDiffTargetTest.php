<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `project_push_diff` (and its REST route `GET /projects/{id}/push/diff?target=`):
 * `target` is the project's staging (or, for a staging, its live project) by id,
 * domain or username, and only that pair's Engine username reaches the Engine.
 */
final class ProjectPushDiffTargetTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    private User $owner;

    private Application $live;

    private Application $staging;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        $this->live = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'domain' => 'site1.example.com', 'status' => 'active']);
        $this->staging = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1stg', 'domain' => 'staging.site1.example.com', 'status' => 'active', 'staging_of_id' => $this->live->id]);
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'other1', 'domain' => 'other1.example.com', 'status' => 'active']);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/StagingController.php:281 -> StagingController::pushDiff (PushDiffResource)
            'engine.example.com/api/projects/*/push/diff*' => Http::response(['data' => [
                'tables_structure_diff' => [],
                'tables_data_diff' => [['database' => 'site1_wp', 'name' => 'wp_posts']],
            ]]),
        ]);
    }

    public function test_the_staging_is_named_by_its_id_or_its_domain(): void
    {
        $key = $this->key();

        $this->assertFalse($this->toolCall($key, 'project_push_diff', ['name' => 'site1', 'target' => (string) $this->staging->id])['isError']);
        $this->assertFalse($this->toolCall($key, 'project_push_diff', ['name' => 'site1', 'target' => 'STAGING.site1.example.com'])['isError']);

        Http::assertSentCount(2);
        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects/site1/push/diff?target=site1stg');
    }

    public function test_a_staging_names_its_live_project(): void
    {
        $this->assertFalse($this->toolCall($this->key(), 'project_push_diff', ['name' => 'site1stg', 'target' => (string) $this->live->id])['isError']);

        Http::assertSent(static fn (Request $request): bool => $request->url() === self::ENGINE.'/projects/site1stg/push/diff?target=site1');
    }

    public function test_a_project_that_is_not_the_pair_never_reaches_the_engine(): void
    {
        $key = $this->key();

        $result = $this->toolCall($key, 'project_push_diff', ['name' => 'site1', 'target' => 'other1']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('is not this project\'s staging or live project', (string) ($result['content'][0]['text'] ?? ''));
        Http::assertNothingSent();
    }

    private function key(): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp`.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $key, string $tool, array $arguments): array
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], [
            'Authorization' => 'Bearer '.$key,
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk();
        $body = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        $lines = array_values(array_filter(array_map(static fn (string $line): string => preg_replace('/^data: /', '', $line) ?? '', explode("\n", $body)), static fn (string $line): bool => str_starts_with($line, '{')));

        return (array) (json_decode((string) end($lines), true)['result'] ?? []);
    }
}
