<?php

namespace PanelAlpha\ClientArea\Mcp;

use PanelAlpha\ClientArea\Contracts\McpAvailability;

/**
 * MCP is always on.
 */
final class McpAlwaysAvailable implements McpAvailability
{
    public function enabled(): bool
    {
        return true;
    }
}
