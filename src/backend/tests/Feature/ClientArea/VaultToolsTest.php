<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Contracts\ProjectSharing;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\Vault\VaultSecretCreateTool;
use PanelAlpha\ClientArea\UserApi\Tools\Vault\VaultSecretDeleteTool;
use PanelAlpha\ClientArea\UserApi\Tools\Vault\VaultSecretListTool;
use PanelAlpha\ClientArea\UserApi\Tools\Vault\VaultSecretStatusTool;
use PanelAlpha\ClientArea\UserApi\Tools\Vault\VaultTool;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PanelAlpha\Community\Mcp\Tools\Server\VaultSecretListTool as ServerVaultSecretListTool;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * The Engine's secret vault on the panel's MCP server, for one project at a
 * time ({@see VaultTool}): the tools carry the Engine tools' names, take the
 * project as `name`, and reach only the entries the Engine says belong to
 * it. The Engine is faked; a secret never passes through any call here.
 *
 * Community replaces these tools with the owner's server-wide ones
 * ({@see ServerVaultSecretListTool}), so each test registers the Client
 * Area's as a paid edition has them.
 */
final class VaultToolsTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    /** The paste form's link token: what must never be logged. */
    private const string LINK_TOKEN = 'fake-link-token-0123456789';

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
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site2', 'status' => 'active']);
        app(McpToolCatalogue::class)->register(VaultSecretCreateTool::class, VaultSecretListTool::class, VaultSecretStatusTool::class, VaultSecretDeleteTool::class);
    }

    public function test_community_keeps_the_owners_server_wide_vault_tools(): void
    {
        $this->refreshApplication();

        $this->assertSame(ServerVaultSecretListTool::class, app(McpToolCatalogue::class)->classOf('vault_secret_list'));
    }

    public function test_a_new_secret_slot_belongs_to_the_project_from_the_start_and_answers_its_one_hour_link(): void
    {
        // Engine: core/app/Http/Controllers/SecretVaultController.php:130 -> store(), 201 {data: entry + url, url_expires_in}
        Http::fake(['engine.example.com/api/vault/secrets' => Http::response(['data' => [
            ...self::entry('vault:abc', 'site1'),
            'url' => 'https://engine.example.com/vault/'.self::LINK_TOKEN,
            'url_expires_in' => 3600,
        ]], 201)]);

        $arguments = [
            'name' => 'site1',
            'type' => 'git_token',
            'purpose' => 'Deploy token for the shop repo',
            'verify_with' => ['repo_url' => 'https://github.com/acme/shop'],
        ];

        // Not the caller's to choose: the entry is always the project's, so a
        // scope or another project is refused as an unknown argument, and
        // nothing reaches the Engine.
        $refused = $this->toolCall($this->key(), 'vault_secret_create', $arguments + ['scope' => 'global', 'project' => 'site2']);
        $this->assertTrue($refused['isError'], 'vault_secret_create took a scope and a project.');
        $this->assertStringContainsString('`scope`, `project` are not arguments of vault_secret_create', $this->text($refused));
        Http::assertNothingSent();

        $result = $this->toolCall($this->key(), 'vault_secret_create', $arguments);

        $this->assertFalse($result['isError'], $this->text($result));
        $this->assertSame('vault:abc', $this->data($result)['ref'] ?? null);
        $this->assertSame(3600, $this->data($result)['url_expires_in'] ?? null);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::ENGINE.'/vault/secrets'
            && $request->data() === [
                'type' => 'git_token',
                'scope' => 'project',
                'project' => 'site1',
                'purpose' => 'Deploy token for the shop repo',
                'verify_with' => ['repo_url' => 'https://github.com/acme/shop'],
            ]);

        // The log has the tool and the project, never the link or an argument.
        $logged = json_encode(ApiActivityLog::query()->get()->toArray());
        $this->assertStringContainsString('vault_secret_create', (string) $logged);
        $this->assertStringNotContainsString(self::LINK_TOKEN, (string) $logged);
        $this->assertStringNotContainsString('Deploy token', (string) $logged);
    }

    public function test_the_list_names_only_the_projects_own_entries_and_never_a_value(): void
    {
        // Engine: core/app/Http/Controllers/SecretVaultController.php:207 -> index(), {data: [entry]} (no secret in an entry)
        Http::fake(['engine.example.com/api/vault/secrets*' => Http::response(['data' => [
            self::entry('vault:mine', 'site1'),
            self::entry('vault:theirs', 'other'),
            self::entry('vault:unclaimed', null),
            [...self::entry('vault:global', null), 'scope' => 'global'],
        ]])]);

        $result = $this->toolCall($this->key(), 'vault_secret_list', ['name' => 'site1', 'type' => 'git_token']);

        $this->assertFalse($result['isError'], $this->text($result));
        $rows = $this->data($result);
        $this->assertSame(['vault:mine'], array_column($rows, 'ref'));
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::ENGINE.'/vault/secrets?type=git_token&scope=project');
    }

    public function test_an_entry_of_another_project_is_unknown_and_never_deleted(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/SecretVaultController.php:243 -> show(), {data: entry}
            'engine.example.com/api/vault/secrets/vault%3Atheirs' => Http::response(['data' => self::entry('vault:theirs', 'other')]),
            'engine.example.com/api/vault/secrets/vault%3Aglobal' => Http::response(['data' => [...self::entry('vault:global', null), 'scope' => 'global']]),
            // Engine: core/app/Http/Controllers/SecretVaultController.php:243 -> show(), 404 for an unknown reference
            'engine.example.com/api/vault/secrets/vault%3Agone' => Http::response(['message' => 'Not found'], 404),
        ]);
        $key = $this->key();

        foreach (['vault:theirs', 'vault:global', 'vault:gone'] as $ref) {
            foreach (['vault_secret_status', 'vault_secret_delete'] as $tool) {
                $result = $this->toolCall($key, $tool, ['name' => 'site1', 'ref' => $ref]);
                $this->assertTrue($result['isError'], "{$tool} {$ref}");
                $this->assertSame(VaultTool::UNKNOWN, $this->text($result), "{$tool} {$ref}");
            }
        }

        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'DELETE');
    }

    public function test_the_projects_own_entry_is_read_and_deleted(): void
    {
        Http::fake(static fn (Request $request) => match ($request->method()) {
            // Engine: core/app/Http/Controllers/SecretVaultController.php:243 -> show(), {data: entry}
            'GET' => Http::response(['data' => self::entry('vault:mine', 'site1')]),
            // Engine: core/app/Http/Controllers/SecretVaultController.php:275 -> destroy(), {data: {ref, deleted}}
            'DELETE' => Http::response(['data' => ['ref' => 'vault:mine', 'deleted' => true]]),
            default => Http::response(null, 500),
        });
        $key = $this->key();

        $status = $this->toolCall($key, 'vault_secret_status', ['name' => 'site1', 'ref' => 'vault:mine']);
        $deleted = $this->toolCall($key, 'vault_secret_delete', ['name' => 'site1', 'ref' => 'vault:mine', 'confirm' => true]);

        $this->assertSame('filled', $this->data($status)['status'] ?? null);
        $this->assertSame(['ref' => 'vault:mine', 'deleted' => true], $this->data($deleted));
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === self::ENGINE.'/vault/secrets/vault%3Amine');
    }

    public function test_a_reference_is_one_vault_key_before_it_reaches_the_engine(): void
    {
        $key = $this->key();

        foreach (['../../projects/site2', 'vault:../x', 'abc', 'vault:'] as $ref) {
            $result = $this->toolCall($key, 'vault_secret_status', ['name' => 'site1', 'ref' => $ref]);
            $this->assertTrue($result['isError'], $ref);
            $this->assertStringContainsString('`vault:<key>`', $this->text($result), $ref);
        }

        Http::assertNothingSent();
    }

    public function test_an_engine_refusal_is_the_tools_error_with_the_engines_message(): void
    {
        // Engine: core/app/Http/Controllers/SecretVaultController.php:312 -> storeRules(), 422 on a bad type
        Http::fake(['engine.example.com/api/vault/secrets' => Http::response(['message' => 'The type field format is invalid.', 'errors' => ['type' => ['The type field format is invalid.']]], 422)]);

        $result = $this->toolCall($this->key(), 'vault_secret_create', ['name' => 'site1', 'type' => 'Bad-Type']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('type', $this->text($result));
    }

    public function test_a_key_limited_to_some_projects_reaches_only_their_vault(): void
    {
        // Engine: core/app/Http/Controllers/SecretVaultController.php:207 -> index(), {data: [entry]}
        Http::fake(['engine.example.com/api/vault/secrets*' => Http::response(['data' => []])]);
        $limited = (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, uniqid('Claude '), null, null, ['site1'])['plain_text_token'];

        $this->assertFalse($this->toolCall($limited, 'vault_secret_list', ['name' => 'site1'])['isError']);
        $refused = $this->toolCall($limited, 'vault_secret_create', ['name' => 'site2', 'type' => 'git_token']);

        $this->assertTrue($refused['isError']);
        $this->assertSame('This token may not reach that project.', $this->text($refused));
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_a_key_limited_to_some_tools_calls_no_other_vault_tool(): void
    {
        $readOnly = $this->key(['vault_secret_list']);

        $refused = $this->toolCall($readOnly, 'vault_secret_delete', ['name' => 'site1', 'ref' => 'vault:mine']);

        $this->assertTrue($refused['isError']);
        Http::assertNothingSent();
    }

    public function test_the_vault_is_the_project_owners_and_no_share_reaches_it(): void
    {
        $this->app->instance(ProjectSharing::class, new class implements ProjectSharing
        {
            public function describe(Application $application, Authenticatable $user): array
            {
                return ['owned' => false, 'owner' => ['name' => 'Owner', 'email' => 'owner@example.com'], 'shared_access' => []];
            }
        });
        $key = $this->key();

        foreach ([
            ['vault_secret_list', []],
            ['vault_secret_status', ['ref' => 'vault:mine']],
            ['vault_secret_create', ['type' => 'git_token']],
            ['vault_secret_delete', ['ref' => 'vault:mine', 'confirm' => true]],
        ] as [$tool, $arguments]) {
            $result = $this->toolCall($key, $tool, ['name' => 'site1', ...$arguments]);
            $this->assertTrue($result['isError'], $tool);
            $this->assertSame("Your access to this project does not allow {$tool}.", $this->text($result), $tool);
        }

        // Every privilege a share could hold still leaves the vault out.
        $every = array_values(array_unique(ApiPrivilegeMap::AREAS));
        $this->assertFalse(ApiPrivilegeMap::allows('secretvault', 'secret', $every, false));
        $this->assertFalse(ApiPrivilegeMap::allows('secretvault', 'write', $every, false));
        $this->assertTrue(ApiPrivilegeMap::allows('secretvault', 'write', [], true));
        Http::assertNothingSent();
    }

    public function test_every_vault_tool_is_found_by_what_it_does_and_names_its_engine_tool(): void
    {
        $catalogue = app(McpToolCatalogue::class);

        foreach (['vault_secret_create', 'vault_secret_list', 'vault_secret_status', 'vault_secret_delete'] as $name) {
            $class = $catalogue->classOf($name);
            $this->assertNotNull($class, $name);
            $this->assertTrue(is_subclass_of($class, VaultTool::class), $name);
            $this->assertContains('name', $class::definition()['inputSchema']['required'], $name);
            $this->assertNotContains($name, McpToolCatalogue::ENGINE_SERVER_TOOLS, $name);
        }
        $this->assertTrue(VaultSecretDeleteTool::definition()['annotations']['destructiveHint']);
        $this->assertTrue(VaultSecretListTool::definition()['annotations']['readOnlyHint']);
    }

    /**
     * An Engine vault row (SecretVaultController::format()): never a secret.
     *
     * @return array<string, mixed>
     */
    private static function entry(string $ref, ?string $project): array
    {
        return [
            'id' => 1,
            'ref' => $ref,
            'type' => 'git_token',
            'scope' => 'project',
            'project' => $project,
            'purpose' => 'Deploy token',
            'verify_with' => null,
            'verification' => null,
            'status' => 'filled',
            'used_count' => 0,
            'last_used_at' => null,
            'created_at' => '2026-12-07T10:00:00+00:00',
            'expires_at' => null,
            'url_expires_at' => '2026-12-07T11:00:00+00:00',
        ];
    }

    /**
     * An MCP key of the owner; its plain text.
     *
     * @param  list<string>|null  $tools
     */
    private function key(?array $tools = null): string
    {
        return (string) app(UserApiTokens::class)->create($this->owner, UserApiKind::MCP, uniqid('Claude '), $tools, null)['plain_text_token'];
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

    /**
     * The Engine's `data` in a tool's answer (`{status, data: {data: …}}`).
     *
     * @param  array<string, mixed>  $result
     * @return array<array-key, mixed>
     */
    private function data(array $result): array
    {
        return (array) (json_decode($this->text($result), true)['data']['data'] ?? []);
    }
}
