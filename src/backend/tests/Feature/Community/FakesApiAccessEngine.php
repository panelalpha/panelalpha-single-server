<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\Community\ApiAccess\EngineApiToken;
use PanelAlpha\EngineClient\EngineConnection;
use Symfony\Component\HttpFoundation\Response;

/**
 * One fake Engine for API access: its MCP tool catalogue and tokens, its REST
 * operations and API tokens, and a REST endpoint behind the pass-through.
 */
trait FakesApiAccessEngine
{
    /** @var list<array<string, mixed>>|null null: an Engine before 2.3.1 */
    private ?array $catalogue = [
        ['name' => 'project_get', 'toolset' => 'projects', 'access' => 'read', 'deletes' => false, 'project_scoped' => true, 'method' => 'GET', 'summary' => 'Get a project'],
        ['name' => 'project_delete', 'toolset' => 'projects', 'access' => 'write', 'deletes' => true, 'project_scoped' => true, 'method' => 'DELETE', 'summary' => 'Delete a project and everything in it'],
        ['name' => 'mysql_database_list', 'toolset' => 'mysqldatabases', 'access' => 'read', 'deletes' => false, 'project_scoped' => true],
        ['name' => 'system_info', 'toolset' => 'system', 'access' => 'read', 'deletes' => false, 'project_scoped' => false],
    ];

    /** @var list<array<string, mixed>>|null null: an Engine without the operations list */
    private ?array $operations = [
        ['key' => 'DELETE /projects/{username}', 'group' => 'projects', 'method' => 'DELETE', 'path' => '/projects/{username}', 'access' => 'write', 'deletes' => true, 'project_scoped' => true, 'summary' => 'Delete a project and everything in it'],
        ['key' => 'GET /projects', 'group' => 'projects', 'method' => 'GET', 'path' => '/projects', 'access' => 'read', 'deletes' => false, 'project_scoped' => false, 'summary' => null],
        ['key' => 'GET /projects/{username}', 'group' => 'projects', 'method' => 'GET', 'path' => '/projects/{username}', 'access' => 'read', 'deletes' => false, 'project_scoped' => true],
        ['key' => 'POST /projects/{username}/push', 'group' => 'projects', 'method' => 'POST', 'path' => '/projects/{username}/push', 'access' => 'write', 'deletes' => false, 'project_scoped' => true],
    ];

    /** @var array<int, array<string, mixed>> the Engine's MCP tokens by id */
    private array $mcpTokens = [];

    /** @var array<int, array<string, mixed>> the Engine's API tokens by id */
    private array $apiTokens = [];

    private int $nextEngineTokenId = 20;

    /** @var list<int> Engine token ids whose change the fake fails */
    private array $failing = [];

    private bool $tokenListFails = false;

    /** The Engine refuses the REST client's call (outside its token's operations). */
    private bool $restRefuses = false;

    /** An Engine that mints every API token without its operation list. */
    private bool $engineIgnoresRoutes = false;

    /** An Engine before 2.4.0: it mints every MCP token without an expiry. */
    private bool $engineIgnoresMcpExpiry = false;

    /** An Engine before 2.3.1: it mints every MCP token without its tool list. */
    private bool $engineIgnoresMcpCommands = false;

    /**
     * Answers a test sets for one Engine call ahead of the rest: "METHOD /path" => [body, status].
     *
     * @var array<string, array{0: array<string, mixed>, 1: int}>
     */
    private array $engineAnswers = [];

    private function fakeApiAccessEngine(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();
            $data = $request->data();

            if (isset($this->engineAnswers[$method.' '.$path])) {
                [$body, $status] = $this->engineAnswers[$method.' '.$path];

                // Engine: core/app/Http/Controllers/User/FileController.php:149 -> the answer the test sets, each citing its own Engine code
                return Http::response($body, $status);
            }

            if ($method === 'GET' && $path === '/api/mcp-tokens/commands') {
                return $this->catalogue === null
                    // Defensive (not an Engine shape): Engine 2.3.0 has no such route, DELETE mcp-tokens/{id} matches it
                    ? Http::response(['message' => 'The GET method is not supported.'], 405)
                    // Engine: core/app/Http/Controllers/McpTokenController.php:178 -> commands()
                    : Http::response(['data' => $this->catalogue]);
            }
            if ($method === 'GET' && $path === '/api/api-tokens/operations') {
                return $this->operations === null
                    // Defensive (not an Engine shape): an Engine before the operations list has no such route
                    ? Http::response(['message' => 'Not found.'], 404)
                    // Engine: core/app/Http/Controllers/ApiTokenController.php:120 -> operations()
                    : Http::response(['data' => $this->operations]);
            }
            if ($method === 'GET' && $path === '/api/projects/all') {
                // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
                return Http::response(['data' => []]);
            }
            if ($this->tokenListFails && $method === 'GET' && in_array($path, ['/api/mcp-tokens', '/api/api-tokens'], true)) {
                // Defensive (not an Engine shape): the Engine fails
                return Http::response(['message' => 'Boom.'], 500);
            }
            if ($method === 'GET' && $path === '/api/mcp-tokens') {
                // Engine: core/app/Http/Controllers/McpTokenController.php:43 -> index()
                return Http::response(['data' => array_values($this->mcpTokens)]);
            }
            if ($method === 'POST' && $path === '/api/mcp-tokens') {
                $id = $this->nextEngineTokenId++;
                $this->mcpTokens[$id] = self::engineToken($id, (string) ($data['name'] ?? ''), [
                    'projects' => $data['projects'] ?? null,
                    'commands' => $this->engineIgnoresMcpCommands ? null : ($data['commands'] ?? null),
                    'expires_at' => isset($data['expires_in']) && ! $this->engineIgnoresMcpExpiry ? '2027-02-22T00:00:00.000000Z' : null,
                ]);

                // Engine: core/app/Http/Controllers/McpTokenController.php:103 -> store()
                return Http::response(['data' => [...$this->mcpTokens[$id], 'plain_text_token' => $id.'|mcp-secret-'.$id]], 201);
            }
            if (preg_match('#^/api/(mcp|api)-tokens/(\d+)(?:/(commands|routes|revoke))?$#', $path, $m) === 1) {
                return $this->tokenChange($m[1], (int) $m[2], $m[3] ?? '', $method, $data);
            }
            if ($method === 'GET' && $path === '/api/api-tokens') {
                // Engine: core/app/Http/Controllers/ApiTokenController.php:39 -> index()
                return Http::response(['data' => array_values($this->apiTokens)]);
            }
            if ($method === 'POST' && $path === '/api/api-tokens') {
                $id = $this->nextEngineTokenId++;
                $this->apiTokens[$id] = self::engineToken($id, (string) ($data['name'] ?? ''), [
                    'routes' => $this->engineIgnoresRoutes ? null : ($data['routes'] ?? null),
                    'projects' => $data['projects'] ?? null,
                    'expires_at' => isset($data['expires_in']) ? '2027-02-22T00:00:00.000000Z' : null,
                ]);

                // Engine: core/app/Http/Controllers/ApiTokenController.php:76 -> store()
                return Http::response(['data' => [...$this->apiTokens[$id], 'plain_text_token' => $id.'|api-secret-'.$id]], 201);
            }
            if (str_starts_with($path, '/api/projects') && $this->restRefuses) {
                // Engine: core/app/Providers/RouteServiceProvider.php:44 -> the `api` routes refuse a token outside its operations
                return Http::response(['message' => 'This token may not call this operation.'], 403, ['Content-Type' => 'application/json']);
            }
            if (str_starts_with($path, '/api/projects')) {
                // Engine: core/app/Http/Controllers/UserController.php:90 -> UserController::index, the REST client's own call
                return Http::response(['data' => [['username' => 'site1']]], 200, ['Content-Type' => 'application/json', 'X-Engine-Internal' => 'drop-me', 'ETag' => '"v1"']);
            }

            // Defensive (not an Engine shape): any other Engine call is a test bug
            return Http::response(['message' => 'unexpected '.$method.' '.$path], 599);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function tokenChange(string $kind, int $id, string $action, string $method, array $data): \GuzzleHttp\Promise\PromiseInterface
    {
        $tokens = $kind === 'mcp' ? $this->mcpTokens : $this->apiTokens;
        if (! isset($tokens[$id])) {
            // Engine: core/app/Http/Controllers/ApiTokenController.php:150 -> a token the Engine does not have is a 404
            return Http::response(['message' => 'Not found.'], 404);
        }
        if (in_array($id, $this->failing, true)) {
            // Defensive (not an Engine shape): the Engine fails this token's change
            return Http::response(['message' => 'Boom.'], 500);
        }

        if ($method === 'DELETE') {
            unset($tokens[$id]);
            $this->store($kind, $tokens);

            // Engine: core/app/Http/Controllers/ApiTokenController.php:199 -> destroy()
            return Http::response(['data' => ['id' => $id]]);
        }

        $tokens[$id] = match ($action) {
            'commands' => [...$tokens[$id], 'commands' => $data['commands'] ?? null],
            'routes' => [...$tokens[$id], 'routes' => $data['routes'] ?? null],
            default => [...$tokens[$id], 'revoked_at' => '2026-11-24T02:00:00.000000Z'],
        };
        $this->store($kind, $tokens);

        // Engine: core/app/Http/Controllers/ApiTokenController.php:150 -> updateRoutes(), revoke() and the MCP twins answer the token
        return Http::response(['data' => $tokens[$id]]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $tokens
     */
    private function store(string $kind, array $tokens): void
    {
        if ($kind === 'mcp') {
            $this->mcpTokens = $tokens;
        } else {
            $this->apiTokens = $tokens;
        }
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function engineToken(int $id, string $name, array $override = []): array
    {
        return [
            'id' => $id, 'name' => $name, 'projects' => null, 'legacy' => false, 'expires_at' => null,
            'last_used_at' => null, 'revoked_at' => null, 'created_at' => '2026-11-24T00:00:00.000000Z',
            ...$override,
        ];
    }

    /**
     * An API token the panel minted and recorded, on the fake Engine too.
     *
     * @param  list<string>|null  $routes
     * @return array{EngineApiToken, string} the row and its plain-text token
     */
    private function recordedApiToken(User $user, ?array $routes = null, int $engineTokenId = 9): array
    {
        $plain = $engineTokenId.'|api-secret-'.$engineTokenId;
        $this->apiTokens[$engineTokenId] = self::engineToken($engineTokenId, 'bot-'.$engineTokenId, ['routes' => $routes]);
        $row = EngineApiToken::query()->create([
            'user_id' => $user->id,
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_token_id' => $engineTokenId,
            'name' => 'bot-'.$engineTokenId,
            'token_digest' => hash('sha256', $plain),
        ]);

        return [$row, $plain];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function apiAccess(string $method, string $uri, array $body = []): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:73 (new endpoint: the API access settings have no legacy caller)
        return $this->json($method, $uri, $body);
    }
}
