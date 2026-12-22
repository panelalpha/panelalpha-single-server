<?php

namespace Tests\Feature\ClientArea\Mcp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\ActivityLog;
use Tests\TestCase;

/**
 * Approving an MCP client on the consent page makes the client's key, so the user's activity log records it like a
 * key made by hand; a refused choice records nothing.
 */
class McpOAuthConsentActivityTest extends TestCase
{
    use McpOAuthFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpOAuth();
    }

    public function test_an_approved_connection_is_in_the_users_activity_log(): void
    {
        $user = User::factory()->create();
        $this->mirror(['site1']);

        $this->approvedCode($user);

        $this->assertSame(['user.mcp.tokens.store'], ActivityLog::query()->where('user_id', $user->id)->pluck('action')->all());
    }

    public function test_a_refused_choice_is_not_logged(): void
    {
        $user = User::factory()->create();
        $this->mirror(['site1']);
        $clientId = $this->registerClient();
        $this->actingAs($user);
        $this->mcpClient('GET', $this->authorizeUri($clientId))->assertRedirect('http://localhost/connect-ai/authorize');
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();

        $this->choose((string) $pending->json('data.auth_token'), ['projects' => null, 'access' => 'full', 'areas' => ['no-such-area']])->assertStatus(422);

        $this->assertSame(0, ActivityLog::query()->where('user_id', $user->id)->count());
    }
}
