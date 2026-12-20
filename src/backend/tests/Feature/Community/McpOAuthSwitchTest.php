<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthGrant;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use Tests\Feature\ClientArea\Mcp\McpOAuthFlow;
use Tests\TestCase;

/**
 * The Community owner's MCP switch (`ApiAccessSwitches`, bound as
 * `McpAvailability`) over the Client Area's OAuth: off, an OAuth bearer is
 * refused before anything is minted, and the consent page is told so.
 */
class McpOAuthSwitchTest extends TestCase
{
    use McpOAuthFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpOAuth();
    }

    public function test_mcp_turned_off_refuses_an_oauth_bearer_before_minting_or_calling_the_engine(): void
    {
        $tokens = $this->tokens(User::factory()->create());
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);

        $response = $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        $response->assertForbidden();
        // The refusal answers the request's id.
        $this->assertSame(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32001, 'message' => 'MCP is turned off in Settings.']], $response->json());
        $this->assertSame(0, McpToken::query()->count());
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/mcp') || str_ends_with($request->url(), '/api/mcp-tokens'));
    }

    public function test_mcp_turned_off_tells_the_consent_page_and_refuses_the_choice(): void
    {
        $this->mirror(['site1']);
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);

        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();

        $this->assertFalse($pending->json('data.mcp_enabled'));
        $this->assertNull($pending->json('data.commands'));
        $this->assertNull($pending->json('data.permissions'));
        $this->assertSame('Claude', $pending->json('data.client_name'));
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/api/mcp-tokens/commands'));

        $refused = $this->choose((string) $pending->json('data.auth_token'), ['projects' => null, 'access' => 'full']);
        $refused->assertForbidden();
        $this->assertSame('MCP is turned off in Settings.', $refused->json('message'));
        $this->assertSame(0, McpOAuthGrant::query()->count());
    }

    public function test_mcp_turned_off_refuses_the_approve_after_a_choice(): void
    {
        $this->mirror(['site1']);
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();
        $this->choose((string) $pending->json('data.auth_token'), ['projects' => null, 'access' => 'read', 'areas' => ['projects']])->assertNoContent();
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);

        $answer = $this->consent('POST', '/oauth/authorize', [
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
        ]);

        // No code for the client while MCP is off.
        $answer->assertForbidden();
        $this->assertSame('MCP is turned off in Settings.', $answer->json('message'));
        $this->assertNull($answer->headers->get('Location'));
    }

    public function test_mcp_turned_off_gives_a_client_approved_before_no_code(): void
    {
        $user = User::factory()->create();
        $clientId = $this->tokens($user)['client_id'];
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);

        $this->actingAs($user);
        $answer = $this->mcpClient('GET', $this->authorizeUri((string) $clientId));

        $location = (string) $answer->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT.'?', $location);
        $this->assertSame('access_denied', $this->queryOf($location)['error']);
        $this->assertArrayNotHasKey('code', $this->queryOf($location));
    }

    public function test_mcp_turned_off_exchanges_no_code_and_refreshes_no_token(): void
    {
        $user = User::factory()->create();
        $tokens = $this->tokens($user);
        [$clientId, $code] = $this->approvedCode($user);
        app(ApiAccessSwitches::class)->saveMcpEnabled(false);

        $exchanged = $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
            'code' => $code,
        ]);
        $refreshed = $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ]);

        foreach ([$exchanged, $refreshed] as $answer) {
            $this->assertSame('access_denied', $answer->json('error'));
            $this->assertNull($answer->json('access_token'));
        }

        app(ApiAccessSwitches::class)->saveMcpEnabled(true);
        $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk();
    }
}
