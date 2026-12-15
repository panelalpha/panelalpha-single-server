<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\Engine\CdnGetTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\UserApi\Tools\TaskGetTool;
use Tests\TestCase;

/**
 * The panel's MCP tools ({@see McpToolCatalogue}) declare what the gate
 * reads: one name each, the definition under that name, a known access, and
 * for a project tool a required `name` and an area the privilege map knows
 * (or none, for an area only the owner writes).
 */
final class McpToolCatalogueTest extends TestCase
{
    use McpToolCatalogueChecks;

    public function test_a_package_adds_tools_and_excludes_its_routes(): void
    {
        $catalogue = new McpToolCatalogue;
        $catalogue->register(TaskGetTool::class);
        $catalogue->exclude(['some.route' => 'A reason.']);

        $this->assertSame(count(McpToolCatalogue::TOOLS), count($catalogue->classes()));
        $this->assertSame(TaskGetTool::class, $catalogue->classes()[count(McpToolCatalogue::TOOLS) - 1]);
        $this->assertSame('A reason.', $catalogue->excludedRoutes()['some.route']);
        $this->assertContains('client-area.hosting.cron.index', $catalogue->routes());
    }

    public function test_a_package_withdraws_tools_its_edition_does_not_offer(): void
    {
        $catalogue = new McpToolCatalogue;
        $catalogue->withdraw(CdnGetTool::NAME, 'no_such_tool');

        $this->assertNull($catalogue->classOf(CdnGetTool::NAME));
        $this->assertCount(count(McpToolCatalogue::TOOLS) - 1, $catalogue->classes());
        $this->assertNotContains(ProjectToolRoutes::NAME_PREFIX.CdnGetTool::NAME, $catalogue->routes());
        // A call by its name is refused as for any tool the catalogue has not got.
        $this->assertSame(404, $catalogue->refusal(CdnGetTool::NAME)->status);
    }

    public function test_no_tool_offers_the_sftp_access_type_the_engine_cannot_change(): void
    {
        $catalogue = new McpToolCatalogue;

        // The route only refuses until the Engine can change the access type,
        // so an agent must not be offered a tool that always fails.
        $this->assertNull($catalogue->classOf('sftp_access_type_set'));
        $this->assertNotContains('client-area.hosting.sftp.set_access_type', $catalogue->routes());
    }
}
