<?php

namespace PanelAlpha\EngineClient\Api;

use Illuminate\Http\Client\Response;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Support\OptionalRoute;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * Engine MCP token and activity-log endpoints. The Engine's tokens belong to its root admin; the caller
 * resolves the Engine client and scopes the tokens it mints for users to a
 * list of project usernames.
 *
 * Thin and stateless; the Engine `data` is returned as arrays.
 */
final class McpApi
{
    /**
     * The Engine's MCP server path. `laravel/mcp` registers the JSON-RPC
     * Streamable HTTP transport at `/mcp` and `/mcp/check`
     * (Engine: `core/routes/mcp.php:11`). The Engine's own `system/info.mcp_url`
     * points at its public IP:2011, which a tenant cannot reach, so the panel rebuilds the URL on the configured `engine-api-url`.
     */
    public const string MCP_PATH = '/mcp';

    /**
     * @param  string|null  $mcpUrlOverride  the caller's override of the MCP server URL
     *                                       (the panel's `engine-mcp-url` setting);
     *                                       null or empty derives it from the API URL
     */
    public function __construct(readonly EngineClient $engine, private readonly ?string $mcpUrlOverride = null) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function tokens(): array
    {
        // Engine: core/routes/api.php:80 → McpTokenController::index, {data:[…]}
        return Payload::objects($this->engine->get('mcp-tokens')->json('data'));
    }

    /**
     * Mint an MCP token. `projects` scopes it to those project usernames (an
     * empty list: no project); null mints an unscoped token that reaches every
     * project, which only the panel's own admin MCP token may ask for.
     *
     * `commands` limits the token to those MCP tools (Engine 2.3.1) and
     * `expires_in` sets its lifetime as a number and a unit (90d, Engine
     * 2.4.0); null leaves either out. Older Engines ignore them, so the caller
     * checks the returned `commands` and `expires_at`.
     *
     * @param  list<string>|null  $projects
     * @param  list<string>|null  $commands
     * @return array<string, mixed>
     */
    public function createToken(string $name, ?array $projects, ?array $commands = null, ?string $expiresIn = null): array
    {
        $body = ['name' => $name];
        if ($projects !== null) {
            $body['projects'] = $projects;
        }
        if ($commands !== null) {
            $body['commands'] = $commands;
        }
        if ($expiresIn !== null) {
            $body['expires_in'] = $expiresIn;
        }

        // Engine: core/routes/api.php:131 → McpTokenController::store (`projects` absent = unscoped,
        // OperatorTokens::mint(projects: null)), 201 {data:{id,name,projects,commands,expires_at,
        // last_used_at,revoked_at,created_at,plain_text_token}}; `projects` answers null for an unscoped token
        return Payload::object($this->engine->post('mcp-tokens', $body)->json('data'));
    }

    /**
     * The MCP tools a token can be limited to (Engine 2.3.1): `name`,
     * `toolset`, `access` (read | write | secret), `deletes` and
     * `project_scoped` per tool, and from a newer Engine `method` (the HTTP
     * verb) and `summary` (the operation's OpenAPI summary, null for none).
     * Null on an Engine before 2.3.1, which has no such route and cannot limit
     * a token's tools.
     *
     * @return list<array<string, mixed>>|null
     */
    public function commandCatalogue(): ?array
    {
        // Engine: core/routes/api.php:118 → McpTokenController::commands, {data:[{name,toolset,method?,summary?,access,deletes,project_scoped}]}.
        // Before 2.3.1 nothing serves the path, or the token delete `DELETE mcp-tokens/{id}` matches it for another verb.
        return OptionalRoute::call(fn (): array => Payload::objects($this->engine->get('mcp-tokens/commands')->json('data')));
    }

    /**
     * Replace a token's MCP tool limit (Engine 2.3.1); null lifts it.
     *
     * @param  list<string>|null  $commands
     * @return array<string, mixed>
     */
    public function setTokenCommands(int $id, ?array $commands): array
    {
        // Engine: core/routes/api.php:121 → McpTokenController::updateCommands, {data:{id,name,projects,commands,…}}
        return Payload::object($this->engine->put('mcp-tokens/'.$id.'/commands', ['commands' => $commands])->json('data'));
    }

    /**
     * Replace a token's project scope with exactly these usernames.
     *
     * @param  list<string>  $projects
     * @return array<string, mixed>
     */
    public function setTokenProjects(int $id, array $projects): array
    {
        // Engine: core/routes/api.php:84 → McpTokenController::updateProjects, {data:{id,name,projects,…}}
        return Payload::object($this->engine->put('mcp-tokens/'.$id.'/projects', ['projects' => $projects])->json('data'));
    }

    /**
     * @return array<string, mixed>
     */
    public function revokeToken(int $id): array
    {
        // Engine: core/routes/api.php:82 → McpTokenController::revoke, {data:{…}}
        return Payload::object($this->engine->put('mcp-tokens/'.$id.'/revoke')->json('data'));
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteToken(int $id): array
    {
        // Engine: core/routes/api.php:84 → McpTokenController::destroy, {data:{id}}
        return Payload::object($this->engine->delete('mcp-tokens/'.$id)->json('data'));
    }

    /**
     * The MCP server URL the panel proxies to.
     *
     * When the Engine advertises a public `mcp_url`, a tenant cannot reach it
     * (the public IP:2011 is refused from inside the project); the hairpin that
     * serves `engine-api-url` proxies the whole host to `core:2011`, so the same
     * origin serves `/mcp`. The caller's override (the panel's `engine-mcp-url`
     * setting) replaces the derivation entirely.
     */
    public function mcpUrl(): string
    {
        $override = $this->mcpUrlOverride;
        if ($override !== null && $override !== '') {
            return rtrim($override, '/');
        }

        $origin = self::origin($this->engine->connection()->url);
        if ($origin === null) {
            throw new EngineUnavailableException('The Engine API URL cannot serve an MCP endpoint.');
        }

        return $origin.self::MCP_PATH;
    }

    /**
     * Stream one MCP request to the Engine's MCP server with the caller's own
     * Engine MCP token. The raw streamed response is
     * returned so the controller can pass status, headers and body through
     * without buffering.
     *
     * @param  array<string, mixed>  $options
     */
    public function proxyMcp(string $method, string $token, array $options = [], string $suffix = ''): Response
    {
        return $this->engine->proxy($method, $this->mcpUrl().$suffix, $token, $options);
    }

    /**
     * The scheme://host[:port] of an absolute Engine URL, or null when it is not
     * an absolute http(s) URL.
     */
    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = Payload::nullableString($parts['scheme'] ?? null);
        $host = Payload::nullableString($parts['host'] ?? null);
        if ($scheme === null || $host === null) {
            return null;
        }

        $origin = $scheme.'://'.$host;
        $port = $parts['port'] ?? null;

        return is_int($port) ? $origin.':'.$port : $origin;
    }
}
