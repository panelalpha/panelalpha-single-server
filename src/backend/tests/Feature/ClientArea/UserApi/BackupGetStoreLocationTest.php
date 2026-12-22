<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\TaskList;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Tasks\ProjectTaskList;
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

    /** The owner is a hosting company's client with MCP on, not a Community panel's own user. */
    private function clientOfAProvider(): void
    {
        $policy = Mockery::mock(UserApiPolicy::class);
        $policy->shouldReceive('active')->andReturn(true);
        $policy->shouldReceive('enabled', 'enabledForProject', 'enabledForService')->andReturn(true);
        $policy->shouldReceive('refusal')->andReturn(null);
        $this->app->instance(UserApiPolicy::class, $policy);
        $this->app->bind(TaskList::class, ProjectTaskList::class);
        $this->app->instance(CommunityPanel::class, new class implements CommunityPanel
        {
            public function active(): bool
            {
                return false;
            }
        });
    }

    /**
     * The result of one `tools/call` on `<panel>/mcp` with an MCP key of the owner.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $tool, array $arguments): array
    {
        $key = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, "Claude {$tool}", null, null)['plain_text_token'];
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

    public function test_a_client_who_is_not_the_operator_gets_nothing_of_the_store(): void
    {
        $this->clientOfAProvider();
        // Engine: core/app/Http/Controllers/User/BackupController.php:146 -> show(), BackupResource with its container and items
        Http::fake(['engine.example.com/api/projects/site1/backups/192*' => Http::response(['data' => [
            'id' => 192,
            'username' => 'site1',
            'container_id' => 31,
            'container' => ['id' => 31, 'name' => 'Office NAS', 'driver' => 'sftp', 'location' => '/srv/nas'],
            'error' => 'Could not write backup object: site1/192/home.tar.gz: Unable to connect to host nas.internal at port 2222.',
            'items' => [['id' => 9, 'remote_path' => 'site1/192/home.tar.gz', 'size_bytes' => 331, 'details' => ['type' => 'files', 'name' => 'home']]],
        ]])]);

        $text = $this->text($this->toolCall('backup_get', ['name' => 'site1', 'id' => 192]));

        foreach (['Office NAS', 'sftp', '/srv/nas', 'nas.internal', '2222', 'home.tar.gz', 'container_id'] as $store) {
            $this->assertStringNotContainsString($store, $text);
        }
        $this->assertStringContainsString(EngineText::BACKUP_NOT_STORED, $text);
        $this->assertStringContainsString('"size_bytes":331', str_replace(' ', '', $text));
    }

    public function test_a_clients_task_and_its_log_name_no_store(): void
    {
        $this->clientOfAProvider();
        $failure = 'Could not write backup object: site1/192/home.tar.gz: Unable to connect to host nas.internal at port 2222.';
        // Engine: core/app/Http/Resources/TaskResource.php:14 -> toArray, its error at core/app/Models/Task.php:324
        $task = ['id' => 12, 'job_type' => 'App\\Jobs\\CreateBackup', 'status' => 'failed', 'username' => 'site1', 'details' => ['action' => 'backup', 'backup_id' => 192, 'error' => $failure]];
        // Engine: core/app/System/Project/Backup.php:136 (the first line), a line is JSON with its text in `msg`
        $log = [
            ['id' => 1, 'log' => '{"ts":1797891541,"stage":null,"level":"info","msg":"Backing up \'site1\' to the backup container \'Office NAS #6\' (sftp)"}'],
            ['id' => 2, 'log' => json_encode(['ts' => 1797891644, 'stage' => null, 'level' => 'error', 'msg' => 'Failed: '.$failure])],
        ];
        Http::fake([
            // Engine: core/app/Http/Controllers/TaskController.php:180-185 -> show
            'engine.example.com/api/tasks/12/logs*' => Http::response(['data' => $log, 'meta' => ['last_page' => 1]]),
            // Engine: core/app/Http/Controllers/TaskController.php:180-185 -> show
            'engine.example.com/api/tasks/12*' => Http::response(['data' => $task + ['logs' => $log]]),
            // Engine: core/app/Http/Controllers/TaskController.php:91-101 -> index
            'engine.example.com/api/tasks*' => Http::response(['data' => [$task], 'meta' => ['last_page' => 1, 'total' => 1]]),
        ]);

        foreach (['task_get' => ['id' => 12], 'task_list' => [], 'task_log_list' => ['id' => 12]] as $tool => $arguments) {
            $text = $this->text($this->toolCall($tool, ['name' => 'site1'] + $arguments));
            $this->assertStringContainsString(EngineText::BACKUP_NOT_STORED, $text, $tool);
            foreach (['nas.internal', 'Office NAS', 'sftp'] as $store) {
                $this->assertStringNotContainsString($store, $text, $tool);
            }
        }

        // CA: src/frontend/client-area/src/views/account/tasks/tasks.api.ts:86
        $lines = (array) $this->actingAs($this->owner)->getJson('/api/community/tasks/12/logs')->assertOk()->json('data.lines');
        $this->assertSame([
            "Backing up 'site1' to the backup storage",
            'Failed: '.EngineText::BACKUP_NOT_STORED,
        ], array_map(static fn (array $line): mixed => json_decode($line['log'], true)['msg'] ?? null, $lines));
    }
}
