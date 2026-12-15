<?php

namespace Tests\Feature\ClientArea\UserApi;

use Tests\TestCase;

/**
 * The Free edition's signed-in routes: each is an MCP tool, excluded with a
 * reason, or pending ({@see McpRouteCoverage}).
 */
final class McpRouteCoverageTest extends TestCase
{
    use McpRouteCoverage;

    public function test_every_signed_in_client_area_route_is_a_tool_excluded_or_pending(): void
    {
        $shared = require __DIR__.'/mcp-route-coverage.php';
        $free = require __DIR__.'/mcp-route-coverage-community.php';

        $this->assertEveryClientAreaRouteIsATool($shared['excluded'], [...$shared['pending'], ...$free['pending']]);
    }
}
