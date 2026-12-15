<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * Whether `<panel>/mcp` serves MCP clients at all. On by default
 * ({@see \PanelAlpha\ClientArea\Mcp\McpAlwaysAvailable}); the Community panel
 * binds the owner's switch.
 */
interface McpAvailability
{
    public function enabled(): bool;
}
