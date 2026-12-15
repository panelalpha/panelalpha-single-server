<?php

namespace Tests\Feature\ClientArea\Mcp;

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PanelAlpha\ClientArea\Sync\ApplicationSynchronizer;
use PanelAlpha\EngineClient\EngineConnection;
use phpseclib4\Crypt\RSA;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\ClientArea\EngineFixtures;

/**
 * An MCP client's OAuth flow against `<panel>/mcp` with a faked Engine: client
 * registration, the authorize request, the consent page's API and Passport's
 * approval, the token endpoint and the `/mcp` call. Shared by the OAuth tests of
 * every edition.
 */
trait McpOAuthFlow
{
    use EngineFixtures;

    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-long-enough';

    /** A key pair for the whole class: generating one per test is slow. */
    private static ?string $keyDir = null;

    /** @var list<int> Engine token ids the fake deleted */
    private array $deleted = [];

    private int $nextTokenId = 7;

    private bool $engineDown = false;

    /** @var list<int> Engine token ids the Engine refuses (revoked on the Connect AI page) */
    private array $refused = [];

    /** @var list<array<string, mixed>>|null the Engine's tool catalogue; null for an Engine before 2.3.1 */
    private ?array $catalogue = [
        ['name' => 'project_get', 'toolset' => 'projects', 'access' => 'read', 'deletes' => false, 'project_scoped' => true],
        ['name' => 'project_update', 'toolset' => 'projects', 'access' => 'write', 'deletes' => false, 'project_scoped' => true],
        ['name' => 'project_delete', 'toolset' => 'projects', 'access' => 'write', 'deletes' => true, 'project_scoped' => true],
        ['name' => 'project_suspend', 'toolset' => 'projects', 'access' => 'write', 'deletes' => false, 'project_scoped' => false],
        ['name' => 'mysql_database_list', 'toolset' => 'mysqldatabases', 'access' => 'read', 'deletes' => false, 'project_scoped' => true],
        ['name' => 'mysql_database_delete', 'toolset' => 'mysqldatabases', 'access' => 'write', 'deletes' => true, 'project_scoped' => true],
        ['name' => 'app_credentials_get', 'toolset' => 'appusers', 'access' => 'secret', 'deletes' => false, 'project_scoped' => true],
        ['name' => 'brand_new_thing', 'toolset' => 'somethingnew', 'access' => 'read', 'deletes' => false, 'project_scoped' => true],
    ];

    /** @var list<array<string, mixed>> the Engine's projects */
    private array $projects = [];

    /** Call from the test's `setUp()`, after `parent::setUp()`. */
    private function setUpMcpOAuth(): void
    {
        Http::preventStrayRequests();
        Cache::flush();

        if (self::$keyDir === null) {
            self::$keyDir = sys_get_temp_dir().'/mcp-oauth-test-keys-'.getmypid();
            @mkdir(self::$keyDir, 0700, true);
            $key = RSA::createKey(2048);
            file_put_contents(self::$keyDir.'/oauth-private.key', (string) $key);
            file_put_contents(self::$keyDir.'/oauth-public.key', (string) $key->getPublicKey());
            chmod(self::$keyDir.'/oauth-private.key', 0600);
            chmod(self::$keyDir.'/oauth-public.key', 0600);
        }
        Passport::loadKeysFrom(self::$keyDir);

        $this->configureEngine();
        $this->fakeEngine();
    }

    private function fakeEngine(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($this->engineDown) {
                // Defensive (not an Engine shape): the Engine is down
                return Http::response('down', 503);
            }
            if ($request->method() === 'POST' && $path === '/api/mcp-tokens') {
                $id = $this->nextTokenId++;

                // Engine: core/app/Http/Controllers/McpTokenController.php:98 -> store()
                return Http::response(['data' => [
                    'id' => $id, 'name' => $request->data()['name'] ?? '', 'projects' => $request->data()['projects'] ?? null,
                    'commands' => $this->catalogue === null ? null : ($request->data()['commands'] ?? null), 'last_used_at' => null,
                    'revoked_at' => null, 'created_at' => '2026-11-18T00:00:00+00:00', 'plain_text_token' => $id.'|engine-secret-'.$id,
                ]], 201);
            }
            if ($request->method() === 'GET' && $path === '/api/mcp-tokens/commands') {
                return $this->catalogue === null
                    // Defensive (not an Engine shape): Engine 2.3.0 has no such route, DELETE mcp-tokens/{id} matches it
                    ? Http::response(['message' => 'The GET method is not supported for route api/mcp-tokens/commands.'], 405)
                    // Engine: core/app/Http/Controllers/McpTokenController.php:182 -> commands()
                    : Http::response(['data' => $this->catalogue]);
            }
            if ($request->method() === 'GET' && $path === '/api/projects/all') {
                // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
                return Http::response(['data' => $this->projects]);
            }
            if ($request->method() === 'DELETE' && preg_match('#^/api/mcp-tokens/(\d+)$#', $path, $m) === 1) {
                $this->deleted[] = (int) $m[1];

                // Engine: core/app/Http/Controllers/McpTokenController.php:146 -> destroy()
                return Http::response(['data' => ['id' => (int) $m[1]]]);
            }
            if ($path === '/mcp' && in_array((int) strtok((string) substr((string) ($request->header('Authorization')[0] ?? ''), 7), '|'), $this->refused, true)) {
                // Engine: core/app/Providers/RouteServiceProvider.php:56 -> auth:sanctum refuses a revoked token
                return Http::response(['message' => 'Unauthenticated.'], 401);
            }
            if ($path === '/mcp') {
                // Engine: core/app/Mcp/Servers/EngineServer.php:61 -> class EngineServer extends Server
                return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]);
            }

            // Defensive (not an Engine shape): any other Engine call is a test bug
            return Http::response(['message' => 'unexpected '.$request->method().' '.$path], 599);
        });
    }

    /**
     * An MCP client's own call to discovery, registration, authorize or the
     * token endpoint (RFC 8414, RFC 9728, RFC 7591, RFC 6749): the shapes are
     * the RFCs', not a Client Area screen's.
     *
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function mcpClient(string $method, string $uri, array $data = []): TestResponse
    {
        if ($method === 'GET') {
            return $this->get($uri);
        }
        if ($method === 'JSON') {
            return $this->postJson($uri, $data);
        }

        return $this->post($uri, $data);
    }

    /**
     * The consent page: its API call, and the form it submits to Passport.
     *
     * @param  array<string, string>  $form
     * @return TestResponse<Response>
     */
    private function consent(string $method, string $uri, array $form = []): TestResponse
    {
        // The SPA's stateful request: the session Passport wrote the request into.
        $headers = ['Referer' => 'http://localhost/connect-ai/authorize'];

        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:178 (new endpoint: the consent page has no legacy caller)
        return $method === 'GET' ? $this->getJson($uri, $headers) : $this->post($uri, $form, $headers);
    }

    /**
     * The consent page keeps the user's choice before it approves.
     *
     * @param  array<string, mixed>  $choice
     * @return TestResponse<Response>
     */
    private function choose(string $authToken, array $choice): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:191 (new endpoint: the consent page has no legacy caller)
        return $this->postJson('/api/community/mcp-oauth/authorization', ['auth_token' => $authToken, ...$choice], ['Referer' => 'http://localhost/connect-ai/authorize']);
    }

    /**
     * Mirror these Engine projects for the Community user.
     *
     * @param  list<string>  $usernames
     */
    private function mirror(array $usernames): void
    {
        $this->projects = array_map(
            fn (string $username, int $i): array => $this->engineProject($i + 1, $username),
            $usernames,
            array_keys($usernames),
        );
        app(ApplicationSynchronizer::class)->sync(EngineConnection::DEFAULT_ID);
    }

    /**
     * The MCP client's call to `<panel>/mcp`, with a bearer or none.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function mcp(?string $bearer, array $body = []): TestResponse
    {
        $headers = ['Accept' => 'application/json, text/event-stream'];
        if ($bearer !== null) {
            $headers['Authorization'] = 'Bearer '.$bearer;
        }

        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31
        return $this->postJson('/mcp', $body, $headers);
    }

    private function challenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '=');
    }

    private function registerClient(string $redirect = self::REDIRECT): string
    {
        $response = $this->mcpClient('JSON', '/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirect]]);
        $response->assertCreated();

        return (string) $response->json('client_id');
    }

    private function authorizeUri(string $clientId): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => $this->challenge(),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'scope' => 'mcp:use',
        ]);
    }

    /** @return array<string, string> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * Register, authorize and approve on the consent page as `$user`.
     *
     * @param  array<string, mixed>|null  $choice  what the page keeps before approving; null: what the page offers chosen
     * @return array{string, string} the client id and the code
     */
    private function approvedCode(User $user, ?array $choice = null, ?string $clientId = null): array
    {
        // A client approved before is approved again without asking, unless it asks for consent.
        $again = $clientId !== null ? '&prompt=consent' : '';
        $clientId ??= $this->registerClient();

        $this->actingAs($user);
        $this->mcpClient('GET', $this->authorizeUri($clientId).$again)->assertRedirect('http://localhost/connect-ai/authorize');

        $pending = $this->consent('GET', '/api/community/mcp-oauth/authorization')->assertOk();
        // The page always keeps a choice before it approves (an approve without one is refused):
        // without one given, the page's own (the client's last choice, else everything).
        $choice ??= array_filter([
            'projects' => $pending->json('data.chosen.projects'),
            'access' => $pending->json('data.chosen.access'),
            'areas' => $pending->json('data.chosen.areas'),
        ], static fn (mixed $value, string $key): bool => $value !== null || $key === 'projects', ARRAY_FILTER_USE_BOTH);
        $this->choose((string) $pending->json('data.auth_token'), $choice)->assertNoContent();
        $answer = $this->consent('POST', '/oauth/authorize', [
            '_token' => (string) $pending->json('data.csrf_token'),
            'auth_token' => (string) $pending->json('data.auth_token'),
        ]);
        $answer->assertRedirect();
        $location = (string) $answer->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT.'?', $location);
        $this->assertSame('xyz', $this->queryOf($location)['state']);
        $this->app['auth']->forgetGuards();

        return [$clientId, $this->queryOf($location)['code']];
    }

    /**
     * @param  array<string, mixed>|null  $choice
     * @return array<string, mixed> the token answer plus `client_id`
     */
    private function tokens(User $user, ?array $choice = null, ?string $clientId = null): array
    {
        [$clientId, $code] = $this->approvedCode($user, $choice, $clientId);

        $response = $this->mcpClient('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
            'code' => $code,
        ]);
        $response->assertOk();

        return [...(array) $response->json(), 'client_id' => $clientId];
    }
}
