<?php

namespace Tests\Feature\ClientArea\Mcp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Http\Middleware\OAuthApproveNeedsChoice;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthEngineToken;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthTokens;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthGrant;
use PanelAlpha\ClientArea\McpOAuth\PassportKeys;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * OAuth for the Client Area's `/mcp` (every edition; this suite runs it in the
 * Community panel), the laravel/mcp way: Laravel Passport is the authorization
 * server and `Mcp::oauthRoutes()` adds discovery and dynamic client
 * registration. The panel's own parts: the consent page's API, the
 * guest hand-off to the Client Area sign-in, and the connection's user MCP
 * key the client's Passport token stands for on the panel's own `/mcp`
 * server – the client's token never reaches the Engine.
 */
class McpOAuthTest extends TestCase
{
    use McpOAuthFlow;
    use RefreshDatabase;

    private const array INITIALIZE = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcpOAuth();
    }


    public function test_discovery_comes_from_laravel_mcp_and_points_at_passport(): void
    {
        $resource = $this->mcpClient('GET', '/.well-known/oauth-protected-resource/mcp')->assertOk();
        $this->assertSame('http://localhost/mcp', $resource->json('resource'));
        $this->assertSame(['http://localhost'], $resource->json('authorization_servers'));
        $this->assertSame(['mcp:use'], $resource->json('scopes_supported'));

        $server = $this->mcpClient('GET', '/.well-known/oauth-authorization-server')->assertOk();
        $this->assertSame('http://localhost/oauth/authorize', $server->json('authorization_endpoint'));
        $this->assertSame('http://localhost/oauth/token', $server->json('token_endpoint'));
        $this->assertSame('http://localhost/oauth/register', $server->json('registration_endpoint'));
        $this->assertSame(['S256'], $server->json('code_challenge_methods_supported'));
    }

    public function test_discovery_and_the_challenge_name_the_panels_own_https_url(): void
    {
        // The stored panel URL's host wins over the one the request came to;
        // the scheme is the visitor's https the container nginx passes on.
        \App\Models\Setting::set('userapp.url', 'https://panel.example.com');
        $this->throughHttpsProxy();

        $resource = $this->mcpClient('GET', '/.well-known/oauth-protected-resource/mcp')->assertOk();
        $this->assertSame('https://panel.example.com/mcp', $resource->json('resource'));
        $this->assertSame(['https://panel.example.com'], $resource->json('authorization_servers'));
        $server = $this->mcpClient('GET', '/.well-known/oauth-authorization-server')->assertOk();
        $this->assertSame('https://panel.example.com/oauth/token', $server->json('token_endpoint'));

        $this->mcp(null)->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="https://panel.example.com/.well-known/oauth-protected-resource/mcp"');
    }

    public function test_an_unauthenticated_mcp_call_points_at_the_resource_metadata(): void
    {
        $response = $this->mcp(null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']);

        $response->assertUnauthorized();
        $this->assertSame(
            'Bearer realm="mcp", resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"',
            $response->headers->get('WWW-Authenticate'),
        );
        Http::assertNothingSent();
    }

    public function test_registration_takes_https_loopback_and_native_app_redirects(): void
    {
        foreach (['https://claude.ai/cb', 'http://'.TestNetwork::LOOPBACK.':33418/callback', 'cursor://anysphere.cursor-retrieval/oauth/callback'] as $uri) {
            $response = $this->mcpClient('JSON', '/oauth/register', ['client_name' => 'Tool', 'redirect_uris' => [$uri]])->assertCreated();
            $this->assertSame('none', $response->json('token_endpoint_auth_method'));
            $this->assertSame([$uri], $response->json('redirect_uris'));
        }

        foreach (['javascript://alert/1', 'not a uri'] as $uri) {
            $response = $this->mcpClient('JSON', '/oauth/register', ['redirect_uris' => [$uri]])->assertStatus(400);
            $this->assertSame('invalid_redirect_uri', $response->json('error'));
        }
    }

    public function test_registration_takes_plain_http_on_a_loopback_host_only(): void
    {
        foreach (['http://localhost:33418/callback', 'http://LOCALHOST/cb', 'http://[::1]:8080/cb'] as $uri) {
            $this->mcpClient('JSON', '/oauth/register', ['client_name' => 'Tool', 'redirect_uris' => [$uri]])->assertCreated();
        }
        $registered = Passport::client()->newQuery()->count();

        // A loopback name inside another host is that other host.
        foreach (['http://evil.example/cb', 'http://localhost.evil.example/cb', 'http://'.TestNetwork::LOOPBACK.'.nip.io/cb', 'HTTP://evil.example/cb'] as $uri) {
            $response = $this->mcpClient('JSON', '/oauth/register', ['client_name' => 'x', 'redirect_uris' => ['https://claude.ai/cb', $uri], 'token_endpoint_auth_method' => 'none'])->assertStatus(400);
            $this->assertSame('invalid_redirect_uri', $response->json('error'), $uri);
            $this->assertStringStartsWith('redirect_uris.1 ', (string) $response->json('error_description'), $uri);
        }
        $this->assertSame(
            'redirect_uris.1 must use https; plain http is allowed only for a loopback host (localhost, '.TestNetwork::LOOPBACK.', [::1]).',
            $this->mcpClient('JSON', '/oauth/register', ['redirect_uris' => ['https://claude.ai/cb', 'http://evil.example/cb']])->json('error_description'),
        );
        $this->assertSame($registered, Passport::client()->newQuery()->count());
    }

    public function test_registration_refuses_fragments_and_wildcards(): void
    {
        $refusals = [
            'https://claude.ai/cb#frag' => 'redirect_uris.0 must not contain a fragment.',
            'https://claude.ai/cb#' => 'redirect_uris.0 must not contain a fragment.',
            'http://localhost/cb#x' => 'redirect_uris.0 must not contain a fragment.',
            'cursor://anysphere.cursor-retrieval/cb#x' => 'redirect_uris.0 must not contain a fragment.',
            'https://evil.example/*' => 'redirect_uris.0 must not contain a wildcard.',
            'https://*.claude.ai/cb' => 'redirect_uris.0 must not contain a wildcard.',
        ];
        foreach ($refusals as $uri => $description) {
            $response = $this->mcpClient('JSON', '/oauth/register', ['client_name' => 'x', 'redirect_uris' => [$uri]])->assertStatus(400);
            $this->assertSame(['error' => 'invalid_redirect_uri', 'error_description' => $description], $response->json(), $uri);
        }
        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function test_anonymous_registration_is_rate_limited_per_address(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->mcpClient('JSON', '/oauth/register', ['redirect_uris' => ['not a uri']])->assertStatus(400);
        }

        $this->mcpClient('JSON', '/oauth/register', ['client_name' => 'Tool', 'redirect_uris' => ['https://claude.ai/cb']])->assertTooManyRequests();
        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function test_a_guest_signs_in_on_the_client_area_and_resumes_the_same_request(): void
    {
        $clientId = $this->registerClient();
        $authorize = $this->authorizeUri($clientId);

        $location = (string) $this->mcpClient('GET', $authorize)->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('http://localhost/connect-ai/authorize?', $location);
        $this->assertSame($authorize, $this->queryOf($location)['resume']);
    }

    public function test_prompt_login_signs_the_user_in_again_and_resumes_the_same_request(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        $authorize = $this->authorizeUri($clientId).'&prompt=login';
        $this->actingAs($user);

        $location = (string) $this->mcpClient('GET', $authorize)->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('http://localhost/connect-ai/authorize?', $location);
        $this->assertSame($authorize, $this->queryOf($location)['resume']);
        $this->assertGuest();

        // Signed in again on the Client Area, the consent page resumes the request.
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);
        $this->mcpClient('GET', $authorize)->assertRedirect('http://localhost/connect-ai/authorize');
        // CA reads: src/frontend/client-area/src/views/connect-ai/McpOAuthConsentView.vue:15 (new endpoint)
        $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk()->assertJsonPath('data.client_name', 'Claude');
    }

    public function test_authorize_stays_on_https_when_the_panel_url_is_https(): void
    {
        // Through the Engine's TLS front and the container nginx the
        // app sees the visitor's https, so Passport's routes answer https and
        // a Secure session cookie with no workaround of their own; otherwise
        // the browser loses the pending request on its way to the consent page.
        \App\Models\Setting::set('userapp.url', 'https://panel.example.com');
        $this->throughHttpsProxy();
        $clientId = $this->registerClient();
        $authorize = $this->authorizeUri($clientId);

        $guest = $this->mcpClient('GET', $authorize)->assertRedirect();
        $this->assertStringStartsWith('https://localhost/connect-ai/authorize?', (string) $guest->headers->get('Location'));
        $this->assertSame($authorize, $this->queryOf((string) $guest->headers->get('Location'))['resume']);
        $this->assertTrue($guest->getCookie((string) config('session.cookie'), false)?->isSecure());

        $this->actingAs(User::factory()->create());
        $signedIn = $this->mcpClient('GET', $authorize)->assertRedirect('https://localhost/connect-ai/authorize');
        $this->assertTrue($signedIn->getCookie((string) config('session.cookie'), false)?->isSecure());
        // The consent page then finds the pending request in the same session.
        // CA reads: src/frontend/client-area/src/views/connect-ai/McpOAuthConsentView.vue:15 (new endpoint)
        $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk()->assertJsonPath('data.client_name', 'Claude');
    }

    public function test_the_consent_page_shows_the_client_and_where_it_goes_back_to(): void
    {
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));

        $response = $this->consent('GET', '/api/community/mcp-oauth/authorization');

        // CA reads: src/frontend/client-area/src/entities/mcp/mcp.api.ts:160-163 (new endpoint)
        $response->assertOk()
            ->assertJsonPath('data.client_name', 'Claude')
            ->assertJsonPath('data.redirect_host', 'claude.ai')
            ->assertJsonPath('data.scopes', ['mcp:use']);
        $this->assertNotSame('', (string) $response->json('data.auth_token'));
        $this->assertNotSame('', (string) $response->json('data.csrf_token'));
    }

    public function test_the_consent_api_needs_a_signed_in_user_and_a_pending_request(): void
    {
        $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertNotFound();
    }

    public function test_denying_sends_access_denied_back_to_the_client(): void
    {
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization');

        $answer = $this->consent('POST', '/oauth/authorize', [
            '_method' => 'DELETE',
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
        ]);

        $location = (string) $answer->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT.'?', $location);
        $this->assertSame('access_denied', $this->queryOf($location)['error']);
    }

    /**
     * A denied request forgets the choice the user saved for it: the next
     * request starts from nothing and needs a fresh choice before it is approved.
     */
    public function test_denying_forgets_the_choice_saved_for_the_request(): void
    {
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();
        $this->choose((string) $pending->json('data.auth_token'), ['projects' => null, 'access' => 'read', 'areas' => ['projects']])->assertNoContent();

        $this->consent('POST', '/oauth/authorize', [
            '_method' => 'DELETE',
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
        ])->assertRedirect();
        $this->assertSame(0, McpOAuthGrant::query()->count());

        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $next = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();
        $this->assertSame('full', $next->json('data.chosen.access'));
        $answer = $this->consent('POST', '/oauth/authorize', [
            '_token' => (string) $next->json('data.csrf_token'),
            'auth_token' => (string) $next->json('data.auth_token'),
        ]);
        $answer->assertForbidden();
        $this->assertSame(OAuthApproveNeedsChoice::NO_CHOICE, $answer->json('message'));
    }

    /**
     * Denying a new request of a client the user connected before, without
     * a new choice, leaves the connection as it is.
     */
    public function test_denying_a_new_request_keeps_a_working_connection(): void
    {
        $user = User::factory()->create();
        $tokens = $this->tokens($user);
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        $this->actingAs($user);
        $this->mcpClient('GET', $this->authorizeUri((string) $tokens['client_id']).'&prompt=consent');
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();
        $this->consent('POST', '/oauth/authorize', [
            '_method' => 'DELETE',
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
        ])->assertRedirect();
        $this->app['auth']->forgetGuards();

        $this->assertSame(1, McpOAuthGrant::query()->count());
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();
    }

    /** @return array<string, array{array<string, string>, bool}> the page's form, and whether Passport refuses it */
    public static function answersThatApproveNothing(): array
    {
        return [
            'denied' => [['_method' => 'DELETE'], false],
            'approved for another request' => [['auth_token' => 'of-another-tab'], true],
        ];
    }

    /**
     * A new choice takes the connection's place only once its request is
     * approved: saved alone, or with an answer that approves nothing, it
     * leaves the client's key and tokens as they are.
     *
     * @param  array<string, string>  $form
     */
    #[DataProvider('answersThatApproveNothing')]
    public function test_a_new_choice_that_is_not_approved_keeps_the_working_connection(array $form, bool $refused): void
    {
        $user = User::factory()->create();
        $tokens = $this->tokens($user);
        $bearer = (string) $tokens['access_token'];
        $this->mcp($bearer, self::INITIALIZE)->assertOk();
        $key = UserApiToken::query()->sole();

        $this->actingAs($user);
        $this->mcpClient('GET', $this->authorizeUri((string) $tokens['client_id']).'&prompt=consent');
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();
        $this->choose((string) $pending->json('data.auth_token'), ['projects' => null, 'access' => 'read', 'areas' => ['projects']])->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->mcp($bearer, self::INITIALIZE)->assertOk();

        $this->actingAs($user);
        $answer = $this->consent('POST', '/oauth/authorize', [
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
            ...$form,
        ]);
        $this->assertSame($refused, $answer->isForbidden());
        $this->assertStringNotContainsString('code=', (string) $answer->headers->get('Location'));
        $this->app['auth']->forgetGuards();

        $this->mcp($bearer, self::INITIALIZE)->assertOk();
        $this->assertSame([$key->id, $key->permissions], [UserApiToken::query()->sole()->id, UserApiToken::query()->sole()->permissions]);
        $this->assertSame('full', McpOAuthGrant::query()->sole()->access);
    }

    /**
     * The consent page decides what the key may do: an approve without the
     * user's saved choice gets no code, even with the user's cookie.
     */
    public function test_an_approve_without_a_saved_choice_is_refused(): void
    {
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();

        $answer = $this->consent('POST', '/oauth/authorize', [
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
        ]);

        $answer->assertForbidden();
        $this->assertSame(OAuthApproveNeedsChoice::NO_CHOICE, $answer->json('message'));
        $this->assertNull($answer->headers->get('Location'));
        $this->assertSame(0, McpOAuthGrant::query()->count());
    }

    /**
     * The pending request belongs to the user it was made for: another user
     * signing in to the same browser neither sees it nor approves it.
     */
    public function test_a_request_made_for_another_user_is_dropped(): void
    {
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();
        $this->choose((string) $pending->json('data.auth_token'), ['projects' => null, 'access' => 'full', 'areas' => (array) $pending->json('data.chosen.areas')])
            ->assertNoContent();

        $this->actingAs(User::factory()->create());

        $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertNotFound();
        $answer = $this->consent('POST', '/oauth/authorize', [
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
        ]);

        $this->assertStringNotContainsString('code=', (string) $answer->headers->get('Location'));
        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_a_connection_without_a_choice_gets_no_key(): void
    {
        $clientId = $this->registerClient();
        $user = User::factory()->create();

        $this->assertNull(app(McpOAuthTokens::class)->for($clientId, $user->id));
        $this->assertSame(0, UserApiToken::query()->count());
    }

    public function test_the_whole_flow_runs_as_a_user_mcp_key_on_the_panels_own_server(): void
    {
        $user = User::factory()->create();
        $tokens = $this->tokens($user);
        $this->assertSame('Bearer', $tokens['token_type']);
        $this->assertSame(3600, $tokens['expires_in']);

        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk()
            ->assertJsonPath('result.serverInfo.name', McpRouter::SERVER_NAME);
        $listed = $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->assertOk();
        $this->assertContains('project_list', array_column((array) $listed->json('result.tools'), 'name'));

        // One key for the client and user, made on the first call and listed
        // on the user's tokens page beside the keys made by hand.
        $key = UserApiToken::query()->sole();
        $this->assertSame([$user->id, 'mcp', 'Claude (OAuth)', $tokens['client_id']], [$key->user_id, $key->kind, $key->name, $key->oauth_client_id]);
        $this->assertNull($key->permissions);
        $this->assertNull($key->projects);
        $this->assertNotNull($key->last_used_at);
        $this->assertSame($key->id, McpOAuthGrant::query()->sole()->user_api_token_id);

        // No Engine token was minted for the connection; the client's token never left the panel.
        $this->assertSame(0, McpOAuthEngineToken::query()->count());
        Http::assertNotSent(static fn ($request): bool => str_contains((string) ($request->header('Authorization')[0] ?? ''), (string) $tokens['access_token']));
    }

    public function test_a_refreshed_token_keeps_the_same_key(): void
    {
        $tokens = $this->tokens(User::factory()->create());
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        $refreshed = $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk();
        $this->assertNotSame($tokens['refresh_token'], $refreshed->json('refresh_token'));

        $this->mcp((string) $refreshed->json('access_token'), self::INITIALIZE)->assertOk();
        $this->assertSame(1, UserApiToken::query()->count());
    }

    public function test_a_wrong_code_verifier_is_refused(): void
    {
        [$clientId, $code] = $this->approvedCode(User::factory()->create());

        $response = $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => str_repeat('a', 43),
            'code' => $code,
        ]);

        $response->assertStatus(400);
        $this->assertSame('invalid_grant', $response->json('error'));
    }

    public function test_an_invalid_access_token_is_refused_before_the_engine(): void
    {
        $this->mcp('not-a-jwt')
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp", error="invalid_token"');

        Http::assertNothingSent();
    }

    public function test_a_revoked_access_token_is_refused(): void
    {
        $tokens = $this->tokens(User::factory()->create());
        Passport::token()->newQuery()->update(['revoked' => true]);

        $this->mcp((string) $tokens['access_token'])->assertUnauthorized();
        Http::assertNotSent(static fn ($request): bool => str_ends_with($request->url(), '/mcp'));
    }

    public function test_deleting_the_key_on_the_tokens_page_ends_the_clients_access(): void
    {
        $tokens = $this->tokens(User::factory()->create());
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        UserApiToken::query()->sole()->delete();

        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp", error="invalid_token"');
        $this->assertSame(0, UserApiToken::query()->count());
        $this->assertSame(0, McpOAuthGrant::query()->count());
        $this->assertTrue((bool) Passport::token()->newQuery()->sole()->revoked);
        $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400);
    }

    public function test_revoking_the_key_ends_the_connection_and_a_new_approval_makes_a_new_key(): void
    {
        $user = User::factory()->create();
        $tokens = $this->tokens($user);
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        UserApiToken::query()->sole()->forceFill(['revoked_at' => now()])->save();

        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertUnauthorized();
        // The connection is over; the revoked key stays listed.
        $this->assertFalse(Passport::token()->newQuery()->where('revoked', false)->exists());
        $this->assertNotNull(UserApiToken::query()->sole()->revoked_at);

        // The client asks again: the consent page is shown (no live grant to
        // skip it), and the new approval's first call makes a new key.
        $again = $this->tokens($user, null, (string) $tokens['client_id']);
        $this->mcp((string) $again['access_token'], self::INITIALIZE)->assertOk();
        $this->assertSame(2, UserApiToken::query()->count());
        $this->assertSame(1, UserApiToken::query()->whereNull('revoked_at')->count());
    }

    public function test_the_first_call_needs_no_engine(): void
    {
        $tokens = $this->tokens(User::factory()->create());

        $this->engineDown = true;
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();
        $this->assertSame(1, UserApiToken::query()->count());
    }

    public function test_a_pasted_connect_ai_token_still_reaches_the_engine_untouched(): void
    {
        $bearer = $this->ownedMcpBearer(6, secret: 'pasted-secret');

        $this->mcp($bearer)->assertOk();

        Http::assertSent(static fn ($request): bool => str_ends_with($request->url(), '/mcp')
            && $request->hasHeader('Authorization', 'Bearer 6|pasted-secret'));
    }

    public function test_prune_ends_a_client_that_can_no_longer_refresh(): void
    {
        $tokens = $this->tokens(User::factory()->create());
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        app(McpOAuthTokens::class)->prune();
        $this->assertSame(1, UserApiToken::query()->count());

        Passport::refreshToken()->newQuery()->update(['revoked' => true]);
        app(McpOAuthTokens::class)->prune();

        $this->assertSame(0, UserApiToken::query()->count());
        $this->assertSame(0, McpOAuthGrant::query()->count());
    }

    public function test_missing_keys_are_made_once_in_the_key_directory(): void
    {
        $dir = sys_get_temp_dir().'/mcp-oauth-new-keys-'.getmypid();
        @mkdir($dir, 0700, true);
        @unlink($dir.'/oauth-private.key');
        @unlink($dir.'/oauth-public.key');
        Passport::loadKeysFrom($dir);

        PassportKeys::ensure();
        $private = (string) file_get_contents($dir.'/oauth-private.key');
        PassportKeys::ensure();

        $this->assertStringContainsString('PRIVATE KEY', $private);
        $this->assertSame($private, file_get_contents($dir.'/oauth-private.key'));
        Passport::loadKeysFrom((string) self::$keyDir);
    }

    public function test_the_consent_page_offers_the_users_projects_and_the_areas_of_every_tool(): void
    {
        $this->mirror(['site1', 'site2']);
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));

        $response = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();

        // CA reads: src/frontend/client-area/src/entities/mcp/mcp.api.ts:166-168 (new endpoint)
        $this->assertSame(['site1', 'site2'], array_column((array) $response->json('data.projects'), 'username'));
        $this->assertSame(['full', 'no_delete', 'read'], $response->json('data.permissions.access'));
        $areas = array_column((array) $response->json('data.permissions.areas'), 'key');
        // In the panel's order: the panel's own areas, then a toolset it does not know as `other`.
        foreach (['projects', 'domains', 'databases', 'files', 'wordpress', 'usage', 'server', 'other'] as $area) {
            $this->assertContains($area, $areas);
        }
        $this->assertSame('other', end($areas));
        $this->assertSame(['projects' => null, 'access' => 'full', 'areas' => $areas, 'commands' => null], $response->json('data.chosen'));
    }

    public function test_the_choice_limits_the_key_to_those_projects_and_tools(): void
    {
        $this->mirror(['site1', 'site2']);
        $user = User::factory()->create();
        $tokens = $this->tokens($user, ['projects' => ['site2'], 'access' => 'read', 'areas' => ['projects', 'databases']]);

        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        $key = UserApiToken::query()->sole();
        $this->assertSame(['site2'], $key->projects);
        $permissions = (array) $key->permissions;
        foreach (['project_list', 'mysql_database_list'] as $read) {
            $this->assertContains($read, $permissions);
        }
        // Writes, and the areas not picked (`project_get` is in usage).
        foreach (['service_domain_create', 'project_limits_set', 'mysql_database_delete', 'app_credentials_get', 'project_get'] as $other) {
            $this->assertNotContains($other, $permissions);
        }

        // The project list keeps to the limit; another project is out of reach before any Engine call.
        $listed = $this->toolCall((string) $tokens['access_token'], 'project_list', []);
        $this->assertSame(['site2'], array_column((array) $listed['data']['data'], 'username'));
        $refused = $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'mysql_database_list', 'arguments' => ['name' => 'site1']]])->assertOk();
        $this->assertTrue($refused->json('result.isError'));
        $this->assertStringContainsString('This token may not reach that project.', (string) $refused->json('result.content.0.text'));
    }

    public function test_a_key_limited_to_some_projects_makes_no_account_change(): void
    {
        $this->mirror(['site1', 'site2']);
        $tokens = $this->tokens(User::factory()->create(), ['projects' => ['site1'], 'access' => 'full', 'areas' => ['projects']]);

        $refused = $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'label_create', 'arguments' => ['title' => 'Shop', 'color' => '#ff0000']]])->assertOk();

        $this->assertTrue($refused->json('result.isError'));
        $this->assertStringContainsString('This token is limited to some projects, so it may not call label_create.', (string) $refused->json('result.content.0.text'));
    }

    /**
     * A key limited to some projects is not offered the account tools it may
     * not call; the project list it may call stays offered.
     */
    public function test_a_key_limited_to_some_projects_is_not_offered_the_account_tools(): void
    {
        $this->mirror(['site1', 'site2']);
        $tokens = $this->tokens(User::factory()->create(), ['projects' => ['site1'], 'access' => 'full', 'areas' => ['projects']]);

        $names = function (string $query) use ($tokens): array {
            $found = $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'search_tools', 'arguments' => ['query' => $query]]])->assertOk();
            $this->assertNotTrue($found->json('result.isError'));
            $answer = json_decode((string) $found->json('result.content.0.text'), true);

            return array_column((array) ($answer['tools'] ?? []), 'name');
        };

        $this->assertNotContains('label_create', $names('label_create'));
        $this->assertContains('project_list', $names('project_list'));

        $listed = $this->mcp((string) $tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list'])->assertOk();
        $this->assertNotContains('label_create', array_column((array) $listed->json('result.tools'), 'name'));
    }

    public function test_full_access_everywhere_and_every_project_is_no_limit(): void
    {
        $this->mirror(['site1']);
        $user = User::factory()->create();
        $clientId = $this->registerClient();
        $this->actingAs($user);
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        // CA reads: src/frontend/client-area/src/views/connect-ai/mcp-oauth-consent.ts:60 (new endpoint)
        $areas = array_column((array) $this->consent('GET', '/api/community/mcp-oauth/authorization')->json('data.permissions.areas'), 'key');
        $this->app['auth']->forgetGuards();

        $tokens = $this->tokens($user, ['projects' => null, 'access' => 'full', 'areas' => $areas]);
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        $key = UserApiToken::query()->sole();
        $this->assertNull($key->permissions);
        $this->assertNull($key->projects);
    }

    public function test_no_deletions_leaves_out_every_delete(): void
    {
        $tokens = $this->tokens(User::factory()->create(), ['projects' => null, 'access' => 'no_delete', 'areas' => ['projects', 'databases']]);

        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        $permissions = (array) UserApiToken::query()->sole()->permissions;
        $this->assertContains('mysql_database_create', $permissions);
        $this->assertNotContains('project_delete', $permissions);
        $this->assertNotContains('mysql_database_delete', $permissions);
    }

    public function test_a_choice_is_refused_when_it_is_not_for_the_pending_request_or_leaves_nothing(): void
    {
        $this->mirror(['site1']);
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $authToken = (string) $this->consent('GET', '/api/community/mcp-oauth/authorization')->json('data.auth_token');

        $this->choose('another-request', ['projects' => null, 'access' => 'full', 'areas' => ['projects']])->assertNotFound();
        $this->choose($authToken, ['projects' => ['someone-elses'], 'access' => 'full', 'areas' => ['projects']])
            ->assertUnprocessable()->assertJsonValidationErrors('projects.0');
        $this->choose($authToken, ['projects' => [], 'access' => 'full', 'areas' => ['projects']])
            ->assertUnprocessable()->assertJsonValidationErrors('projects');
        $this->choose($authToken, ['projects' => null, 'access' => 'full', 'areas' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('areas');
        $this->choose($authToken, ['projects' => null, 'access' => 'full', 'areas' => ['not-an-area']])
            ->assertUnprocessable()->assertJsonValidationErrors('areas.0');
        $this->assertSame(0, McpOAuthGrant::query()->count());
    }

    public function test_an_engine_before_2_3_1_still_offers_the_panels_own_tools(): void
    {
        $this->catalogue = null;
        $this->mirror(['site1']);
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));

        $response = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();

        // CA reads: src/frontend/client-area/src/views/connect-ai/mcp-oauth-consent.ts:67 (new endpoint)
        $offered = array_column((array) $response->json('data.commands'), 'name');
        $this->assertContains('project_list', $offered);
        $this->assertNotContains('brand_new_thing', $offered);
    }

    public function test_approving_a_client_again_ends_its_connection_and_makes_the_key_with_the_new_choice(): void
    {
        $this->mirror(['site1', 'site2']);
        $user = User::factory()->create();
        $first = $this->tokens($user);
        $this->mcp((string) $first['access_token'], self::INITIALIZE)->assertOk();
        $firstKey = UserApiToken::query()->sole()->id;

        $second = $this->tokens($user, ['projects' => ['site1'], 'access' => 'read', 'areas' => ['projects']], (string) $first['client_id']);

        // The old connection ended: its key deleted, its Passport token refused.
        $this->assertNull(UserApiToken::query()->find($firstKey));
        $this->mcp((string) $first['access_token'], self::INITIALIZE)->assertUnauthorized();

        $this->mcp((string) $second['access_token'], self::INITIALIZE)->assertOk();
        $key = UserApiToken::query()->sole();
        $this->assertSame(['site1'], $key->projects);
        $this->assertContains('project_list', (array) $key->permissions);
        $this->assertNotContains('mysql_database_list', (array) $key->permissions);

        // The next consent starts from it.
        $this->actingAs($user);
        $this->mcpClient('GET', $this->authorizeUri((string) $first['client_id']).'&prompt=consent');
        $this->consent('GET', '/api/community/mcp-oauth/authorization')
            // CA reads: src/frontend/client-area/src/views/connect-ai/mcp-oauth-consent.ts:59-64 (new endpoint)
            ->assertJsonPath('data.chosen.projects', ['site1'])
            ->assertJsonPath('data.chosen.access', 'read')
            ->assertJsonPath('data.chosen.areas', ['projects']);
    }

    public function test_a_connection_with_an_engine_token_moves_onto_a_key_with_the_same_reach(): void
    {
        $this->mirror(['site1', 'site2']);
        $user = User::factory()->create();
        $tokens = $this->tokens($user, ['projects' => ['site2'], 'access' => 'read', 'areas' => ['projects']]);
        // As the panel kept a connection before: its Engine token, minted with the choice.
        $mcpToken = McpToken::query()->create(['user_id' => $user->id, 'engine_id' => EngineConnection::DEFAULT_ID, 'engine_token_id' => 41, 'name' => 'Claude (OAuth)', 'projects' => ['site2']]);
        McpOAuthEngineToken::query()->create(['oauth_client_id' => $tokens['client_id'], 'user_id' => $user->id, 'mcp_token_id' => $mcpToken->id, 'engine_token' => '41|engine-secret-41']);

        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        $key = UserApiToken::query()->sole();
        $this->assertSame(['site2'], $key->projects);
        $this->assertSame(McpOAuthGrant::query()->sole()->commands, $key->permissions);
        $this->assertSame(0, McpOAuthEngineToken::query()->count());
        $this->assertSame([41], $this->deleted);
    }

    public function test_revoking_the_key_forgets_the_choice(): void
    {
        $tokens = $this->tokens(User::factory()->create(), ['projects' => null, 'access' => 'read', 'areas' => ['projects']]);
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        UserApiToken::query()->sole()->forceFill(['revoked_at' => now()])->save();
        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertUnauthorized();

        $this->assertSame(0, McpOAuthGrant::query()->count());
    }

    public function test_the_consent_page_offers_every_tool_a_key_can_reach(): void
    {
        $this->mirror(['site1']);
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));

        $response = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();

        // CA reads: src/frontend/client-area/src/views/connect-ai/mcp-oauth-consent.ts:67 (new endpoint)
        $offered = array_column((array) $response->json('data.commands'), 'name');
        // The panel's own tools; no Engine tool is offered.
        foreach (['project_list', 'service_domain_create', 'label_create', 'project_get', 'mysql_database_delete'] as $tool) {
            $this->assertContains($tool, $offered);
        }
        $this->assertNotContains('brand_new_thing', $offered);
        $this->assertNotContains('project_clone', $offered);
    }

    public function test_the_user_may_pick_single_tools_within_the_offer(): void
    {
        $this->mirror(['site1']);
        $tokens = $this->tokens(User::factory()->create(), ['projects' => null, 'access' => 'no_delete', 'areas' => ['usage', 'databases'], 'commands' => ['project_get', 'mysql_database_delete']]);

        $this->mcp((string) $tokens['access_token'], self::INITIALIZE)->assertOk();

        $this->assertSame(['project_get'], UserApiToken::query()->sole()->permissions);
    }

    public function test_a_tool_outside_the_offer_is_refused(): void
    {
        $this->mirror(['site1']);
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));
        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();

        $this->choose((string) $pending->json('data.auth_token'), ['projects' => null, 'access' => 'full', 'areas' => ['projects'], 'commands' => ['project_clone']])
            ->assertStatus(422);
    }

    public function test_the_consent_page_says_mcp_is_on(): void
    {
        $clientId = $this->registerClient();
        $this->actingAs(User::factory()->create());
        $this->mcpClient('GET', $this->authorizeUri($clientId));

        $this->assertTrue($this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk()->json('data.mcp_enabled'));
    }

    public function test_an_oauth_connections_tool_call_is_logged_as_its_key(): void
    {
        $this->mirror(['site1']);
        $user = User::factory()->create();
        $tokens = $this->tokens($user);

        $this->toolCall((string) $tokens['access_token'], 'project_list', []);

        $row = ApiActivityLog::query()->sole();
        $this->assertSame(ApiActivityLog::TOKEN_USER, $row->token_type);
        $this->assertSame('Claude (OAuth)', $row->token_name);
        $this->assertSame(UserApiToken::query()->sole()->id, $row->token_id);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame('project_list', $row->action);
        $this->assertSame('success', $row->status);
    }

    /**
     * A `tools/call` that must succeed; its tool's JSON answer.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCall(string $bearer, string $tool, array $arguments): array
    {
        $answer = $this->mcp($bearer, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]])->assertOk();
        $this->assertFalse((bool) $answer->json('result.isError'), (string) $answer->getContent());

        return (array) json_decode((string) $answer->json('result.content.0.text'), true);
    }

    /**
     * What the container nginx sends the app for a visitor on https: its own
     * loopback as the peer, the visitor's address and the trusted scheme.
     */
    private function throughHttpsProxy(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => TestNetwork::LOOPBACK])
            ->withHeaders(['X-Forwarded-For' => TestNetwork::public(9), 'X-Forwarded-Proto' => 'https']);
    }
}
