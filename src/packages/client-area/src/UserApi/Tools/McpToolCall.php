<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;

/**
 * One call of a panel tool ({@see McpTool}), after the gate: the user and the
 * key they called with (none for the browser on the tool's own route,
 * {@see ProjectToolRoutes}), the call's arguments, for a project tool the
 * project its `name` named, already checked as reachable and allowed, and
 * whether it came over MCP (`tools/call`, {@see PanelToolRunner}) rather than
 * the tool's own route (the browser or a REST key).
 */
final readonly class McpToolCall
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public PanelUser $user,
        public ?UserApiToken $token,
        public array $arguments,
        public ?Application $project = null,
        public bool $mcp = false,
    ) {}

    /**
     * The same call with its arguments as the tool's schema reads them
     * ({@see ToolArguments}).
     *
     * @param  array<string, mixed>  $arguments
     */
    public function withArguments(array $arguments): self
    {
        return new self($this->user, $this->token, $arguments, $this->project, $this->mcp);
    }
}
