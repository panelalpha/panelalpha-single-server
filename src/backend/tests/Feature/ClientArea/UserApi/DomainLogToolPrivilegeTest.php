<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A domain's webserver logs need `general.view_webserver_logs` on the domain
 * log routes and their MCP tools, as on the Logs page and `/webserver-logs`:
 * they hand out client IPs, URLs and user agents.
 */
final class DomainLogToolPrivilegeTest extends TestCase
{
    use RefreshDatabase;
    use WithheldPrivilegeFixtures;

    private User $owner;

    private Application $project;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        $this->owner = User::factory()->create();
        $this->project = Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
        // Engine: core/app/Http/Controllers/User/Domain/LogFileController.php:36 -> index (and :70 download)
        Http::fake(['*' => Http::response(['data' => [['file' => 'access.log', 'mtime' => 1, 'size' => 3]]])]);
    }

    /**
     * @return array<string, array{string, array<string, string>, string}>
     */
    public static function tools(): array
    {
        return [
            'domain_log_list' => ['domain_log_list', [], '/log-files'],
            'domain_log_download' => ['domain_log_download', ['filename' => 'access.log'], '/log-files/access.log'],
        ];
    }

    /**
     * @param  array<string, string>  $arguments
     */
    #[DataProvider('tools')]
    public function test_the_logs_are_refused_without_the_webserver_logs_privilege(string $tool, array $arguments, string $path): void
    {
        $this->ownerWithout($this->owner, ['site1'], 'general.view_webserver_logs');

        $result = $this->toolCall($this->mcpKey($this->owner), $tool, ['name' => 'site1', 'domain' => 'site1.example.com', ...$arguments]);

        $this->assertTrue($result['isError'] ?? false);
        $this->assertSame("Your access to this project does not allow {$tool}.", $this->toolText($result));
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: a REST key calls the tool's own route)
        $this->actingAs($this->owner)->getJson("/api/projects/{$this->project->id}/domains/site1.example.com{$path}")->assertForbidden();
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/log-files'));
    }

    /**
     * @param  array<string, string>  $arguments
     */
    #[DataProvider('tools')]
    public function test_the_logs_pass_the_gate_with_the_webserver_logs_privilege(string $tool, array $arguments, string $path): void
    {
        $this->ownerWithout($this->owner, ['site1'], 'general.view_php_logs');

        $result = $this->toolCall($this->mcpKey($this->owner), $tool, ['name' => 'site1', 'domain' => 'site1.example.com', ...$arguments]);

        $this->assertNotSame("Your access to this project does not allow {$tool}.", $this->toolText($result));
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), $path));
    }
}
