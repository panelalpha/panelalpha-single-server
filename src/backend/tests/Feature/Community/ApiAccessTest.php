<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Access\Capability;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthEngineToken;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * API access (`/api/community/api-access`): the REST API and MCP switches,
 * their live key counts and what a key can be limited to (the user API's
 * REST operations and MCP tools). There is
 * no panel-wide list of allowed tools or operations: a key's own limit is the
 * only one.
 */
class ApiAccessTest extends TestCase
{
    use EngineFixtures;
    use FakesApiAccessEngine;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->configureEngine();
        $this->fakeApiAccessEngine();
    }

    private function owner(): User
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return $user;
    }

    /**
     * An MCP token the panel minted for the owner, on the fake Engine too.
     *
     * @param  list<string>|null  $commands
     */
    private function recordedMcpToken(User $user, int $engineTokenId, ?array $commands, ?string $revokedAt = null): void
    {
        $this->mcpTokens[$engineTokenId] = self::engineToken($engineTokenId, 'Claude', ['commands' => $commands, 'revoked_at' => $revokedAt]);
        McpToken::query()->create([
            'user_id' => $user->id,
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_token_id' => $engineTokenId,
            'name' => 'Claude',
        ]);
    }

    /**
     * A REST key of the owner; its id.
     *
     * @param  list<string>|null  $permissions
     */
    private function restKey(User $user, ?array $permissions = null, ?string $expiresIn = null): int
    {
        return (int) app(UserApiTokens::class)->create($user, UserApiKind::REST, uniqid('CI '), $permissions, $expiresIn)['id'];
    }

    public function test_a_guest_is_refused_and_another_edition_has_no_such_page(): void
    {
        $this->apiAccess('GET', '/api/community/api-access')->assertUnauthorized();
        $this->apiAccess('PUT', '/api/community/api-access', ['rest_enabled' => false])->assertUnauthorized();
        $this->apiAccess('GET', '/api/connect-ai/api-access')->assertUnauthorized();

        $this->owner();
        $this->bindMultiUserEdition([]);
        $this->connectAiFor(false);

        $this->apiAccess('GET', '/api/community/api-access')->assertNotFound();
        $this->apiAccess('GET', '/api/connect-ai/api-access')->assertNotFound();
        $this->apiAccess('PUT', '/api/community/api-access', ['rest_enabled' => false])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_another_edition_answers_the_read_to_whom_connect_ai_lets_choose_a_tokens_commands(): void
    {
        $user = $this->owner();
        $other = User::factory()->create();
        $this->bindMultiUserEdition([]);
        $this->connectAiFor(['oauth' => true, 'commands' => true], (int) $user->getKey());
        $this->app->instance(UserApiPolicy::class, new class implements UserApiPolicy
        {
            public function enabled(PanelUser $user, string $kind): bool
            {
                return $kind === UserApiKind::MCP;
            }

            public function refusal(PanelUser $user, string $kind): ?string
            {
                return $this->enabled($user, $kind) ? null : 'The API is not available to this account.';
            }

            public function enabledForProject(PanelUser $user, Application $application, string $kind): bool
            {
                return $this->enabled($user, $kind);
            }

            public function enabledForService(PanelUser $user, int $serviceId, string $kind): bool
            {
                return $this->enabled($user, $kind);
            }

            public function active(PanelUser $user): bool
            {
                return true;
            }
        });
        app(UserApiTokens::class)->create($user, UserApiKind::MCP, uniqid('Claude '), null, null);
        app(UserApiTokens::class)->create($other, UserApiKind::MCP, 'Theirs', null, null);

        $response = $this->apiAccess('GET', '/api/community/api-access')->assertOk();

        // The user's own switches (the edition's policy) and keys, the panel's catalogue.
        $this->assertSame(['enabled' => true, 'active_tokens' => 1], $response->json('mcp'));
        $this->assertSame(['enabled' => false, 'active_tokens' => 0, 'catalog_available' => true], $response->json('rest'));
        $this->assertContains('project_list', array_column((array) $response->json('catalog.mcp'), 'name'));
        // The switches stay the Community owner's.
        $this->apiAccess('PUT', '/api/community/api-access', ['rest_enabled' => true])->assertNotFound();

        // Whom the map does not let choose gets nothing.
        $this->actingAs($other);
        $this->apiAccess('GET', '/api/community/api-access')->assertNotFound();
    }

    /**
     * The edition's `/home` capabilities with this `connect_ai` (for one user, or every one).
     *
     * @param  false|array{oauth: bool, commands: bool}  $connectAi
     */
    private function connectAiFor(false|array $connectAi, ?int $userId = null): void
    {
        $this->app->instance(ClientAreaCapabilities::class, new class($connectAi, $userId) implements ClientAreaCapabilities
        {
            /** @param  false|array{oauth: bool, commands: bool}  $connectAi */
            public function __construct(private readonly false|array $connectAi, private readonly ?int $userId) {}

            public function capabilities(?PanelUser $user, array $app): array
            {
                $mine = $user !== null && ($this->userId === null || $user->getAuthIdentifier() === $this->userId);

                return [...Capability::community(), Capability::CONNECT_AI => $mine ? $this->connectAi : false];
            }
        });
    }

    public function test_the_page_answers_both_switches_and_both_catalogues(): void
    {
        $this->owner();

        $response = $this->apiAccess('GET', '/api/community/api-access')->assertOk();

        $this->assertSame(['enabled' => true, 'active_tokens' => 0], $response->json('mcp'));
        $this->assertSame(['enabled' => true, 'active_tokens' => 0, 'catalog_available' => true], $response->json('rest'));
        // MCP is the user API's too: the panel's own tools beside the Engine's it does not answer.
        $mcp = array_column((array) $response->json('catalog.mcp'), null, 'name');
        $this->assertSame(['name', 'toolset', 'method', 'access', 'deletes', 'summary', 'panel', 'project_scoped'], array_keys($mcp['label_list']));
        $this->assertSame([true, false], [$mcp['label_list']['panel'], $mcp['label_list']['project_scoped']]);
        // A key limited to some projects calls a project's tools and the project list only.
        $this->assertTrue($mcp['project_list']['project_scoped']);
        $this->assertTrue($mcp['domain_list']['project_scoped']);
        // REST is the user API's: the panel's own operations beside the Engine's it does not answer.
        $rest = array_column((array) $response->json('catalog.rest'), null, 'key');
        $this->assertSame(['key' => 'GET /labels', 'group' => 'labels', 'method' => 'GET', 'path' => '/labels', 'access' => 'read', 'deletes' => false, 'summary' => 'List your labels', 'panel' => true, 'project_scoped' => false], $rest['GET /labels']);
        $this->assertTrue($rest['GET /server-accounts/{application}/domains']['project_scoped']);
        $this->assertArrayHasKey('GET /community/settings', $rest);
        $this->assertSame(rtrim(config()->string('app.url'), '/').'/api', $response->json('rest_base_url'));
    }

    public function test_the_token_dialog_reads_the_owners_answer_at_the_address_every_edition_serves(): void
    {
        $this->owner();

        $answer = $this->apiAccess('GET', '/api/community/api-access')->assertOk()->json();

        $this->assertSame($answer, $this->apiAccess('GET', '/api/connect-ai/api-access')->assertOk()->json());
        // Only the read: the owner saves the switches at the Community address.
        $this->apiAccess('PUT', '/api/connect-ai/api-access', ['rest_enabled' => false])->assertMethodNotAllowed();
    }

    public function test_an_engine_without_its_catalogues_still_offers_the_panels_operations_and_tools(): void
    {
        $this->owner();
        $this->operations = null;
        $this->catalogue = null;

        $response = $this->apiAccess('GET', '/api/community/api-access')->assertOk();

        $this->assertSame(['enabled' => true, 'active_tokens' => 0, 'catalog_available' => true], $response->json('rest'));
        $this->assertSame([true], array_values(array_unique(array_column((array) $response->json('catalog.mcp'), 'panel'))));
        $this->assertContains('label_list', array_column((array) $response->json('catalog.mcp'), 'name'));
        $this->assertContains('GET /labels', array_column((array) $response->json('catalog.rest'), 'key'));
    }

    public function test_catalogue_rows_carry_a_summary_and_method_or_null(): void
    {
        $this->owner();

        $catalog = $this->apiAccess('GET', '/api/community/api-access')->assertOk()->json('catalog');
        $tools = array_column($catalog['mcp'], null, 'name');
        $operations = array_column($catalog['rest'], null, 'key');

        // Every tool is the panel's own; the Free owner's overlay is one of them.
        $this->assertSame(['Read a project', true], [$tools['project_get']['summary'], $tools['project_get']['panel']]);
        $this->assertSame(['PUT', 'Set a project\'s overlay', true, true], [$tools['project_overlay_set']['method'], $tools['project_overlay_set']['summary'], $tools['project_overlay_set']['panel'], $tools['project_overlay_set']['project_scoped']]);
        // An Engine operation the Client Area has no route for is the panel's own tool.
        $this->assertSame([true, true], [$tools['wp_cli_run']['panel'], $tools['wp_cli_run']['project_scoped']]);
        $this->assertSame(['GET', 'List a project\'s settings'], [$tools['project_setting_list']['method'], $tools['project_setting_list']['summary']]);
        // The Free owner runs the server: the Engine's server tools are the panel's own for them.
        $this->assertSame([true, true], [$tools['backup_restore_into']['panel'], $tools['backup_restore_into']['project_scoped']]);
        $this->assertSame([true, false], [$tools['system_info']['panel'], $tools['system_info']['project_scoped']]);
        $this->assertSame('List your labels', $operations['GET /labels']['summary']);
    }

    public function test_a_switch_left_out_stays_as_it_is(): void
    {
        $this->owner();
        $this->apiAccess('PUT', '/api/community/api-access', ['rest_enabled' => false])->assertOk();

        $mcpOnly = $this->apiAccess('PUT', '/api/community/api-access', ['mcp_enabled' => false])->assertOk();
        $this->assertFalse($mcpOnly->json('rest.enabled'));
        $this->assertFalse($mcpOnly->json('mcp.enabled'));

        $nothing = $this->apiAccess('PUT', '/api/community/api-access', [])->assertOk();
        $this->assertFalse($nothing->json('rest.enabled'));
        $this->assertFalse($nothing->json('mcp.enabled'));
    }

    public function test_an_allowed_list_sent_with_a_change_is_refused_and_touches_nothing(): void
    {
        $user = $this->owner();
        $this->recordedMcpToken($user, 11, null);
        $key = $this->restKey($user);

        // There is no panel-wide list any more: a client that still sends one is told, not ignored.
        $response = $this->apiAccess('PUT', '/api/community/api-access', [
            'mcp_allowed' => ['project_get'],
            'rest_allowed' => ['GET /nope'],
            'rest_enabled' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors(['mcp_allowed', 'rest_allowed']);

        $this->assertArrayNotHasKey('rest_enabled', (array) $response->json('errors'));
        $this->assertTrue(app(ApiAccessSwitches::class)->restEnabled());
        $this->assertNull($this->mcpTokens[11]['commands']);
        $this->assertNull(UserApiToken::query()->findOrFail($key)->permissions);
        $this->assertSame([], DB::table('settings')->where('name', 'like', 'userapp.api-access.%')->pluck('name')->all());
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT' && str_contains($request->url(), '-tokens/'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidSwitches(): array
    {
        return [
            'REST on or off not a boolean' => [['rest_enabled' => 'maybe'], 'rest_enabled'],
            'MCP on or off not a boolean' => [['mcp_enabled' => 'maybe'], 'mcp_enabled'],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSwitches')]
    public function test_a_switch_that_is_not_a_boolean_is_refused(array $body, string $field): void
    {
        $this->owner();

        $response = $this->apiAccess('PUT', '/api/community/api-access', $body)->assertStatus(422);

        $this->assertSame([$field], array_keys((array) $response->json('errors')));
        $this->assertTrue(app(ApiAccessSwitches::class)->restEnabled());
        $this->assertTrue(app(ApiAccessSwitches::class)->mcpEnabled());
    }

    public function test_the_rest_api_is_turned_off_and_on_without_touching_a_key(): void
    {
        $user = $this->owner();
        $key = $this->restKey($user, ['GET /labels']);

        $off = $this->apiAccess('PUT', '/api/community/api-access', ['rest_enabled' => false])->assertOk();
        $this->assertFalse($off->json('rest.enabled'));
        $this->assertTrue($off->json('mcp.enabled'));
        $this->assertFalse(app(ApiAccessSwitches::class)->restEnabled());
        $this->assertSame(['GET /labels'], UserApiToken::query()->findOrFail($key)->permissions);
        $this->assertNull(UserApiToken::query()->findOrFail($key)->revoked_at);
        $this->assertFalse($this->apiAccess('GET', '/api/community/api-access')->json('rest.enabled'));

        $on = $this->apiAccess('PUT', '/api/community/api-access', ['rest_enabled' => true])->assertOk();
        $this->assertTrue($on->json('rest.enabled'));
        $this->assertTrue(app(ApiAccessSwitches::class)->restEnabled());
    }

    public function test_active_tokens_counts_the_owners_rest_keys_neither_revoked_nor_expired(): void
    {
        $user = $this->owner();
        $this->restKey($user);
        $this->restKey($user, null, '90d');
        UserApiToken::query()->whereKey($this->restKey($user))->update(['revoked_at' => now()]);
        UserApiToken::query()->whereKey($this->restKey($user))->update(['expires_at' => now()->subDay()]);
        app(UserApiTokens::class)->create($user, UserApiKind::MCP, uniqid('Claude '), null, null);

        $this->assertSame(2, $this->apiAccess('GET', '/api/community/api-access')->assertOk()->json('rest.active_tokens'));
    }

    public function test_an_engine_whose_mcp_token_list_fails_counts_every_recorded_mcp_token(): void
    {
        Exceptions::fake();
        $user = $this->owner();
        $this->recordedMcpToken($user, 11, null);
        $this->recordedMcpToken($user, 12, null, '2026-11-01T00:00:00.000000Z');
        $this->tokenListFails = true;

        $this->assertSame(2, $this->apiAccess('GET', '/api/community/api-access')->assertOk()->json('mcp.active_tokens'));
        Exceptions::assertReported(EngineRequestException::class);
    }

    public function test_mcp_is_turned_off_and_on_without_touching_a_token(): void
    {
        $user = $this->owner();
        $this->recordedMcpToken($user, 11, ['project_get']);

        $off = $this->apiAccess('PUT', '/api/community/api-access', ['mcp_enabled' => false])->assertOk();
        $this->assertFalse($off->json('mcp.enabled'));
        $this->assertTrue($off->json('rest.enabled'));
        $this->assertFalse(app(ApiAccessSwitches::class)->mcpEnabled());
        $this->assertFalse(app(\PanelAlpha\ClientArea\Contracts\McpAvailability::class)->enabled());
        $this->assertSame(['project_get'], $this->mcpTokens[11]['commands']);
        $this->assertNull($this->mcpTokens[11]['revoked_at']);
        $this->assertFalse($this->apiAccess('GET', '/api/community/api-access')->json('mcp.enabled'));

        $on = $this->apiAccess('PUT', '/api/community/api-access', ['mcp_enabled' => true])->assertOk();
        $this->assertTrue($on->json('mcp.enabled'));
        $this->assertTrue(app(ApiAccessSwitches::class)->mcpEnabled());
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PUT' && str_contains($request->url(), '-tokens/'));
    }

    public function test_mcp_active_tokens_counts_live_connect_ai_tokens_and_no_oauth_connection(): void
    {
        $user = $this->owner();
        $this->recordedMcpToken($user, 11, null);
        $this->recordedMcpToken($user, 12, null, '2026-11-01T00:00:00.000000Z');
        $this->recordedMcpToken($user, 13, null);
        $this->mcpTokens[13]['expires_at'] = '2020-01-01T00:00:00.000000Z';
        $this->recordedMcpToken($user, 14, null);
        $this->mcpTokens[14]['expires_at'] = '2099-01-01T00:00:00.000000Z';
        $this->recordedMcpToken($user, 15, null);
        McpOAuthEngineToken::query()->create([
            'oauth_client_id' => app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/cb'])->getKey(),
            'user_id' => $user->id,
            'mcp_token_id' => McpToken::query()->where('engine_token_id', 15)->value('id'),
            'engine_token' => '15|oauth-secret',
        ]);
        $this->mcpTokens[16] = self::engineToken(16, 'operator');
        // The MCP keys made on the Connect AI page count too, an OAuth approval's do not.
        $keys = app(UserApiTokens::class);
        $keys->create($user, UserApiKind::MCP, 'Codex', null, null);
        $keys->revoke($user, (int) $keys->create($user, UserApiKind::MCP, 'Old', null, null)['id']);
        $keys->create($user, UserApiKind::MCP, 'Claude (OAuth)', null, null, null, (string) app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/cb'])->getKey());
        $keys->create($user, UserApiKind::REST, uniqid('CI '), null, null);

        $this->assertSame(3, $this->apiAccess('GET', '/api/community/api-access')->assertOk()->json('mcp.active_tokens'));
    }

    public function test_the_migration_deletes_the_stored_allowed_lists(): void
    {
        DB::table('settings')->insert([
            ['name' => 'userapp.api-access.mcp-allowed', 'value' => '["project_get"]'],
            ['name' => 'userapp.api-access.rest-allowed', 'value' => '["GET /projects"]'],
            ['name' => ApiAccessSwitches::REST_ENABLED, 'value' => '0'],
        ]);

        $migration = require base_path('../packages/community/database/migrations/2026_11_24_300000_delete_api_access_allowed_lists.php');
        $migration->up();

        $this->assertSame(
            [ApiAccessSwitches::REST_ENABLED],
            DB::table('settings')->where('name', 'like', 'userapp.api-access.%')->pluck('name')->all(),
        );
    }
}
