<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;

/**
 * What a key can be limited to, as the API access answer lists it: the user
 * API's REST operations and MCP tools ({@see UserApiCatalogue}), each with
 * `project_scoped` – whether a key limited to some projects may call it.
 * Given the user, only what that user's keys can reach: the Reseller Area's
 * operations and tools for a reseller alone, as `tools/list` filters them.
 * Without a user (the Community owner's settings), everything.
 */
final class ApiAccessCatalogue
{
    public function __construct(
        private readonly McpToolCatalogue $panelTools,
        private readonly UserApiCatalogue $userApi,
    ) {}

    /**
     * @return array{mcp: list<array<string, mixed>>, rest: list<array<string, mixed>>}
     */
    public function both(?Authenticatable $user = null): array
    {
        return ['mcp' => $this->mcp($user), 'rest' => $this->rest($user)];
    }

    /**
     * The REST operations: `project_scoped` is an operation on one project.
     *
     * @return list<array<string, mixed>>
     */
    public function rest(?Authenticatable $user = null): array
    {
        return array_map(static fn (array $operation): array => [
            ...$operation,
            'project_scoped' => ClientAreaApiRoutes::isProjectPath(Payload::string($operation['path'] ?? null)),
        ], $this->userApi->rest($user));
    }

    /**
     * The MCP tools: `project_scoped` is a tool a key limited to some projects
     * may call (a project's tool and the project list).
     *
     * @return list<array<string, mixed>>
     */
    public function mcp(?Authenticatable $user = null): array
    {
        return array_map(function (array $tool): array {
            $class = $this->panelTools->classOf($tool['name']);

            return [
                ...$tool,
                'project_scoped' => $class === null
                    || $class::SCOPE === McpTool::PROJECT
                    || in_array($tool['name'], PanelToolRunner::LIMITED_ACCOUNT_TOOLS, true),
            ];
        }, $this->userApi->mcp($user));
    }
}
