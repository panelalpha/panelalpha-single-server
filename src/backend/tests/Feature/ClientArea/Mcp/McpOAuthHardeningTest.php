<?php

namespace Tests\Feature\ClientArea\Mcp;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * The panel's OAuth server for `/mcp`, on bad or concurrent input:
 * - `prompt` sent as an array on `GET /oauth/authorize` is `invalid_request`;
 * - of two refreshes with one refresh token, the one that loses the atomic
 *   revoke gets `invalid_grant`;
 * - dynamic client registration refuses control and text-direction characters
 *   in `client_name`, which the consent page shows, as the user's own key names do.
 */
class McpOAuthHardeningTest extends TestCase
{
    use McpOAuthFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpOAuth();
    }

    public function test_a_prompt_sent_as_an_array_is_invalid_request(): void
    {
        $clientId = $this->registerClient();

        $response = $this->mcpClient('GET', $this->authorizeUri($clientId).'&prompt[]=none');

        $response->assertStatus(400);
        $this->assertSame('invalid_request', $response->json('error'));
    }

    /**
     * The race replayed in one process: right after this request revoked the
     * old access token (the step before the refresh token's revoke), the other
     * request with the same refresh token rotates it.
     */
    public function test_a_refresh_that_loses_the_race_for_one_refresh_token_is_invalid_grant(): void
    {
        $tokens = $this->tokens(User::factory()->create());
        $raced = false;
        DB::listen(static function (QueryExecuted $query) use (&$raced): void {
            if ($raced || ! str_starts_with(strtolower(ltrim($query->sql)), 'update') || ! str_contains($query->sql, 'oauth_access_tokens')) {
                return;
            }
            $raced = true;
            DB::table('oauth_refresh_tokens')->where('revoked', false)->update(['revoked' => true]);
        });

        $response = $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ]);

        $this->assertTrue($raced, 'The refresh never revoked the old access token.');
        $response->assertStatus(400);
        $this->assertSame('invalid_grant', $response->json('error'));
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
    }

    public function test_a_client_name_with_control_or_direction_characters_is_refused(): void
    {
        $before = Passport::client()->newQuery()->count();

        foreach (["Claude\u{202E}\u{2066} (PanelAlpha)\u{2069}", "Claude\u{0007}", "\u{200B}", "Clau\u{200B}de", "Clau\u{200D}de", "\u{3164}", "Clau\u{034F}de", "Clau\u{E0041}de"] as $name) {
            $response = $this->mcpClient('JSON', '/oauth/register', ['client_name' => $name, 'redirect_uris' => [self::REDIRECT]]);

            $response->assertStatus(400);
            $this->assertSame('invalid_client_metadata', $response->json('error'));
        }

        $this->assertSame($before, Passport::client()->newQuery()->count());
        $this->mcpClient('JSON', '/oauth/register', ['client_name' => 'Claude (PanelAlpha)', 'redirect_uris' => [self::REDIRECT]])->assertCreated();
    }

    /** The consent page shows the name, so it has to draw something. */
    public function test_a_client_name_that_draws_nothing_is_refused(): void
    {
        $before = Passport::client()->newQuery()->count();

        foreach (["\u{0301}\u{0301}", "\u{FE0F}\u{FE0F}", "Clau\u{2028}de", "Clau\u{2800}de"] as $name) {
            $response = $this->mcpClient('JSON', '/oauth/register', ['client_name' => $name, 'redirect_uris' => [self::REDIRECT]]);

            $response->assertStatus(400);
            $this->assertSame('invalid_client_metadata', $response->json('error'));
        }

        $this->assertSame($before, Passport::client()->newQuery()->count());
        $this->mcpClient('JSON', '/oauth/register', ['client_name' => "دستیار\u{200C}من \u{1F469}\u{200D}\u{1F4BB}", 'redirect_uris' => [self::REDIRECT]])->assertCreated();
    }

    /** laravel/mcp also takes the name as `name`, so the rule holds there too. */
    public function test_the_name_alias_with_control_or_direction_characters_is_refused(): void
    {
        $before = Passport::client()->newQuery()->count();

        foreach (["test-\u{202E}\u{2066}-client", "Claude\u{0007}", "\u{200B}", "\u{0301}\u{0301}"] as $name) {
            $response = $this->mcpClient('JSON', '/oauth/register', ['name' => $name, 'redirect_uris' => [self::REDIRECT]]);

            $response->assertStatus(400);
            $this->assertSame('invalid_client_metadata', $response->json('error'));
            $this->assertSame('name must show something and must not contain control, text-direction or invisible characters.', $response->json('error_description'));
        }

        $this->assertSame($before, Passport::client()->newQuery()->count());
        $this->mcpClient('JSON', '/oauth/register', ['name' => 'Claude (PanelAlpha)', 'redirect_uris' => [self::REDIRECT]])->assertCreated();
    }
}
