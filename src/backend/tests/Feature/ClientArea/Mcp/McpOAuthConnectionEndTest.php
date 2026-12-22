<?php

namespace Tests\Feature\ClientArea\Mcp;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthGrant;
use PanelAlpha\ClientArea\Models\UserApiToken;
use Tests\TestCase;

/**
 * An OAuth connection on `/mcp` ends when its key does, and keeps what the
 * user allowed on the consent page:
 * - revoking or deleting the connection's key on the tokens page ends the
 *   connection at once: the old refresh token is refused and the next
 *   authorize asks the user again;
 * - the connection's tools are changed only by approving the client again,
 *   as its projects are;
 * - no token for a user who no longer exists;
 * - one authorization code gives one token pair.
 */
final class McpOAuthConnectionEndTest extends TestCase
{
    use McpOAuthFlow;
    use RefreshDatabase;

    private const array INITIALIZE = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']];

    private const string CONSENT_PAGE = 'http://localhost/connect-ai/authorize';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpOAuth();
    }

    public function test_revoking_the_connections_key_ends_it_at_once(): void
    {
        $user = User::factory()->create();
        $tokens = $this->connected($user);
        $key = UserApiToken::query()->sole();

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:174
        $this->actingAs($user)->putJson("/api/user-api/tokens/{$key->id}/revoke")->assertOk();

        $this->assertConnectionEnded($user, $tokens);
        $this->assertNotNull($key->refresh()->revoked_at);
    }

    public function test_deleting_the_connections_key_ends_it_at_once(): void
    {
        $user = User::factory()->create();
        $tokens = $this->connected($user);
        $key = UserApiToken::query()->sole();

        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:179
        $this->actingAs($user)->deleteJson("/api/user-api/tokens/{$key->id}")->assertOk();

        $this->assertConnectionEnded($user, $tokens);
        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_the_connections_tools_are_not_changed_on_the_tokens_page(): void
    {
        $user = User::factory()->create();
        $this->connected($user, ['projects' => null, 'access' => 'read', 'areas' => ['projects']]);
        $key = UserApiToken::query()->sole();
        $chosen = $key->permissions;
        $this->assertIsArray($chosen);
        $this->assertNotContains('project_delete', $chosen);

        $this->actingAs($user);
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:163
        $widened = $this->putJson("/api/user-api/tokens/{$key->id}/permissions", ['permissions' => null]);
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:85
        $everyTool = $this->putJson("/api/mcp-tokens/{$key->id}/commands", ['commands' => null]);

        $this->assertSame([422, 422], [$widened->status(), $everyTool->status()]);
        $this->assertArrayHasKey('permissions', (array) $widened->json('errors'));
        $this->assertSame($chosen, $key->refresh()->permissions);
    }

    public function test_a_refresh_for_a_user_who_was_deleted_is_access_denied(): void
    {
        $user = User::factory()->create();
        $tokens = $this->connected($user);
        $issued = Passport::token()->newQuery()->count();

        $user->delete();
        $response = $this->refresh($tokens);

        $this->assertSame('access_denied', $response->json('error'));
        $this->assertSame($issued, Passport::token()->newQuery()->count());
    }

    /**
     * The race replayed in one process: right after this exchange issued its
     * access token (before it revokes the code), the other exchange of the same
     * code revokes it.
     */
    public function test_an_exchange_that_loses_the_race_for_one_code_is_invalid_grant(): void
    {
        [$clientId, $code] = $this->approvedCode(User::factory()->create());
        $raced = false;
        DB::listen(static function (QueryExecuted $query) use (&$raced): void {
            if ($raced || ! str_starts_with(strtolower(ltrim($query->sql)), 'insert') || ! str_contains($query->sql, 'oauth_access_tokens')) {
                return;
            }
            $raced = true;
            DB::table('oauth_auth_codes')->where('revoked', false)->update(['revoked' => true]);
        });

        $response = $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
            'code' => $code,
        ]);

        $this->assertTrue($raced, 'The exchange never issued an access token.');
        $response->assertStatus(400);
        $this->assertSame('invalid_grant', $response->json('error'));
        $this->assertArrayNotHasKey('access_token', (array) $response->json());
    }

    /**
     * A client connected for the user, its key made by the first call.
     *
     * @param  array<string, mixed>|null  $choice
     * @return array<string, mixed>
     */
    private function connected(User $user, ?array $choice = null): array
    {
        $tokens = $this->tokens($user, $choice);
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();
        $this->app['auth']->forgetGuards();

        return $tokens;
    }

    /**
     * The old refresh token is refused, and the client's next authorize goes
     * to the consent page instead of straight back with a code.
     *
     * @param  array<string, mixed>  $tokens
     */
    private function assertConnectionEnded(User $user, array $tokens): void
    {
        $this->app['auth']->forgetGuards();
        $refresh = $this->refresh($tokens);
        $this->assertSame([400, 'invalid_grant'], [$refresh->getStatusCode(), $refresh->json('error')]);
        $this->assertSame(0, McpOAuthGrant::query()->count());

        $this->actingAs($user);
        $this->mcpClient('GET', $this->authorizeUri((string) $tokens['client_id']))->assertRedirect(self::CONSENT_PAGE);
    }

    /**
     * @param  array<string, mixed>  $tokens
     * @return \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function refresh(array $tokens): \Illuminate\Testing\TestResponse
    {
        return $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ]);
    }
}
