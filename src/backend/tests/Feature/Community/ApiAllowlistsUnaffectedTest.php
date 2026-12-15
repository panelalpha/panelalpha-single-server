<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Contracts\UserApiGate;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\Community\ApiAccess\ApiAccessSwitches;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use Tests\Feature\ClientArea\Mcp\McpOAuthFlow;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The paid Admin Area's kill switches and IP allowlists for the users' keys
 * do not exist in Community: its owner's own switches decide
 * (`ApiAccessSwitches`), and neither the paid settings' keys nor a token's
 * `allowed_ips` refuse a Connect AI token or an OAuth connection on
 * `<panel>/mcp`.
 */
class ApiAllowlistsUnaffectedTest extends TestCase
{
    use McpOAuthFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpOAuth();

        // What the paid settings would refuse with: MCP off, and the caller
        // outside every list.
        app(PanelSettings::class)->set('user-api.mcp-enabled', '0');
        app(PanelSettings::class)->set('user-api.allowed-ips', TestNetwork::net('PUBLIC_2'));
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::public(10)]);
    }

    public function test_community_binds_its_switches_and_no_allowlist(): void
    {
        $gate = app(UserApiGate::class);

        $this->assertInstanceOf(ApiAccessSwitches::class, $gate);
        $this->assertNull($gate->refusal(UserApiKind::MCP, TestNetwork::public(10), [TestNetwork::public2(1)]));
        $this->assertNull($gate->refusal(UserApiKind::REST, TestNetwork::public(10), [TestNetwork::public2(1)]));
        app(ApiAccessSwitches::class)->saveRestEnabled(false);
        $this->assertSame(ApiAccessSwitches::REST_OFF, $gate->refusal(UserApiKind::REST, null, null));
    }

    public function test_a_connect_ai_token_with_an_allowlist_is_still_forwarded(): void
    {
        $bearer = $this->ownedMcpBearer(6);
        McpToken::query()->update(['allowed_ips' => json_encode([TestNetwork::public2(1)])]);

        $this->mcp($bearer, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
        $this->assertSame(0, ApiActivityLog::query()->count());
    }

    public function test_an_oauth_connection_with_an_allowlist_is_still_forwarded(): void
    {
        $tokens = $this->tokens(User::factory()->create());
        $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
        UserApiToken::query()->update(['allowed_ips' => json_encode([TestNetwork::public2(1)])]);

        $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
        $this->assertSame(0, ApiActivityLog::query()->count());
    }
}
