<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PanelAlpha\ClientArea\Access\FreeEditionAccounts;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A Business panel switched to Community (`installer.sh --edition
 * single-server-community --allow-edition-change`) keeps the client accounts
 * the paid edition made; in single-user mode none of them may reach the
 * owner's server.
 *
 * Contract, while the panel runs without an Admin Area:
 * - only the owner signs in: the user the paid edition marked as the
 *   single-server default (`users.config.is_ss_default`), else the first user;
 * - any other account gets 422 "This account is inactive while the panel runs
 *   the free edition." after a correct password, and the same 403 on an
 *   existing session (the Client Area routes and Community's owner settings),
 *   on its REST and MCP keys and on its Connect AI token; `/home` ends its
 *   session;
 * - its rows stay for a move back to a paid edition;
 * - a panel that never ran a paid edition (no `users.config`) refuses nobody.
 */
final class FreeEditionAccountsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string PASSWORD = 'Client-Password1!';

    protected function setUp(): void
    {
        parent::setUp();
        // A session (Sanctum stateful), as the Client Area's.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    /**
     * The paid edition's `users.config` column (edition-pro's migration), left
     * by the move to Community, a client account first (the lowest id) and the
     * marked owner after it.
     *
     * @return array{User, User}
     */
    private function panelMovedDownFromBusiness(): array
    {
        if (! Schema::hasColumn('users', 'config')) {
            Schema::table('users', static function (Blueprint $t): void {
                $t->json('config')->nullable();
            });
        }
        $client = User::factory()->create(['email' => 'client@example.com', 'password' => self::PASSWORD]);
        $owner = User::factory()->create(['email' => 'owner@example.com', 'password' => self::PASSWORD]);
        $owner->forceFill(['config' => json_encode(['is_ss_default' => true], JSON_THROW_ON_ERROR)])->save();

        return [$client, $owner];
    }

    public function test_only_the_owner_signs_in(): void
    {
        [$client] = $this->panelMovedDownFromBusiness();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->postJson('/api/login', ['email' => 'client@example.com', 'password' => self::PASSWORD])
            ->assertUnprocessable()
            // CA reads: src/frontend/client-area/src/views/auth/login/login-errors.ts:40-41 (the error list)
            ->assertJsonPath('errors.email.0', FreeEditionAccounts::INACTIVE);
        $this->assertGuest();
        $this->assertDatabaseHas('users', ['id' => $client->id]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:225
        $this->postJson('/api/login', ['email' => 'owner@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->assertAuthenticated();
    }

    public function test_an_existing_session_of_another_account_is_refused_and_home_ends_it(): void
    {
        [$client, $owner] = $this->panelMovedDownFromBusiness();

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        $this->actingAs($client)->getJson('/api/notifications')
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (the error message)
            ->assertJsonPath('message', FreeEditionAccounts::INACTIVE);
        // Community's owner settings carry no `user-action`.
        // CA: src/frontend/client-area/src/views/account/settings/free-settings.api.ts:22
        $this->actingAs($client)->getJson('/api/community/settings')
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (the error message)
            ->assertJsonPath('message', FreeEditionAccounts::INACTIVE);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:260
        $this->actingAs($client)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.store.ts:45 (no `user`: the sign-in page)
            ->assertJsonMissingPath('user');
        $this->assertGuest();

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        $this->actingAs($owner)->getJson('/api/notifications')->assertOk();
    }

    public function test_the_keys_and_connect_ai_token_of_another_account_are_refused(): void
    {
        // A key's call, not the browser's: no session.
        $this->flushHeaders();
        config(['sanctum.stateful' => []]);
        $this->configureEngine();
        [$client] = $this->panelMovedDownFromBusiness();
        $rest = (string) app(UserApiTokens::class)->create($client, UserApiKind::REST, 'CI', null, null)['plain_text_token'];
        $mcp = (string) app(UserApiTokens::class)->create($client, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];
        $connectAi = $this->ownedMcpBearer(6, $client, 'client-engine-token');
        $mcpCall = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'project_list', 'arguments' => new \stdClass]];

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21 (here a REST client with its key)
        $this->getJson('/api/notifications', ['Authorization' => 'Bearer '.$rest])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56-57 (the error message)
            ->assertJsonPath('message', FreeEditionAccounts::INACTIVE);
        $this->app['auth']->forgetGuards();

        foreach ([$mcp, $connectAi] as $bearer) {
            // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
            $this->postJson('/mcp', $mcpCall, ['Authorization' => 'Bearer '.$bearer, 'Accept' => 'application/json, text/event-stream'])
                ->assertForbidden()
                // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the JSON-RPC error an MCP client shows)
                ->assertJsonPath('error.message', FreeEditionAccounts::INACTIVE);
            $this->app['auth']->forgetGuards();
        }

        // Nothing reached the Engine.
        Http::assertNothingSent();
    }

    public function test_a_panel_that_never_ran_a_paid_edition_refuses_nobody(): void
    {
        User::factory()->create();
        $second = User::factory()->create(['email' => 'second@example.com', 'password' => self::PASSWORD]);

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        $this->actingAs($second)->getJson('/api/notifications')->assertOk();
    }
}
