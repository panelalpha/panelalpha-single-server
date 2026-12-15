<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;

/**
 * What a user API key can be given: over REST the Client Area routes offered
 * to keys ({@see ClientAreaApiRoutes}), by operation (`GET /labels`), and over
 * MCP the panel's own tools ({@see McpToolCatalogue}), by name. A REST
 * operation is described by the tool that runs the same route, when there is
 * one.
 *
 * A REST row: `key`, `group`, `method`, `path`, `access`, `deletes`,
 * `summary`, `panel`. An MCP row: `name`, `toolset`, `method`, `access`,
 * `deletes`, `summary`, `panel`.
 */
final class UserApiCatalogue
{
    public function __construct(
        private readonly McpToolCatalogue $tools,
        private readonly ClientAreaApiRoutes $routes,
    ) {}

    /**
     * The REST operations a user key can call, by path; for a caller, the ones
     * their account can use ({@see ClientAreaApiRoutes::all()}).
     *
     * @return list<array{key: string, group: string, method: string, path: string, access: string, deletes: bool, summary: string|null, panel: true}>
     */
    public function rest(?Authenticatable $caller = null): array
    {
        $rows = [];
        foreach ($this->routes->all($caller) as $operation => $route) {
            $parts = explode(' ', $operation, 2);
            $method = $parts[0];
            $path = $parts[1] ?? '';
            $tool = $this->tools->toolOfRoute((string) $route->getName());
            $row = $tool === null ? null : $tool::row();
            $rows[] = [
                'key' => $operation,
                'group' => $row['toolset'] ?? self::groupOf($path),
                'method' => $method,
                'path' => $path,
                'access' => $row['access'] ?? ($method === 'GET' ? 'read' : 'write'),
                'deletes' => $row['deletes'] ?? $method === 'DELETE',
                'summary' => $row['summary'] ?? null,
                'panel' => true,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

        return $rows;
    }

    /**
     * The MCP tools a user token can call, as {@see rest()}: the panel's own
     * (no Engine tool is passed through); for a caller, the ones their account
     * can use, as {@see rest()} (no Reseller Area tool but a reseller's).
     *
     * @return list<array{name: string, toolset: string, method: string|null, access: string, deletes: bool, summary: string|null, panel: bool}>
     */
    public function mcp(?Authenticatable $caller = null): array
    {
        if ($this->routes->reachesResellerArea($caller)) {
            return $this->tools->rows();
        }

        $rows = [];
        foreach ($this->tools->classes() as $class) {
            if (! $this->routes->isResellerRoute(McpToolCatalogue::routeOf($class))) {
                $rows[] = $class::row();
            }
        }

        return $rows;
    }

    /**
     * The names a token of this kind may be limited to.
     *
     * @return list<string>
     */
    public function names(string $kind): array
    {
        return $kind === UserApiKind::MCP
            ? array_column($this->mcp(), 'name')
            : array_column($this->rest(), 'key');
    }

    /**
     * The group of an operation no tool describes: its path's first segment
     * after a project's (`/projects/{application}/cron-jobs` is `cron-jobs`).
     */
    private static function groupOf(string $path): string
    {
        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $segment): bool => $segment !== '' && ! str_starts_with($segment, '{')));
        if (count($segments) > 1 && in_array($segments[0], ['projects', 'server-accounts', 'services', 'instances'], true)) {
            return $segments[1];
        }

        return $segments[0] ?? 'account';
    }
}
