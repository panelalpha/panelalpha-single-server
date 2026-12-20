<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCatalogue;

/**
 * What every MCP tool of the catalogue declares, the edition's own included
 * ({@see McpToolCatalogue::register()}): one name each, the definition under
 * that name, a known access and scope, annotations that follow the access,
 * and for a project tool a required `name` and an area the privilege map
 * knows.
 */
trait McpToolCatalogueChecks
{
    public function test_every_tool_is_declared_once_and_described_under_its_name(): void
    {
        $catalogue = app(McpToolCatalogue::class);
        $names = array_map(static fn (string $class): string => $class::NAME, $catalogue->classes());

        $this->assertSame(array_values(array_unique($names)), $names);
        $this->assertNotContains('', $names);
        $this->assertSame($names, array_column($catalogue->definitions(), 'name'));
        $this->assertSame($names, array_column($catalogue->rows(), 'name'));
        $this->assertNotContains('search_tools', $names);
        $this->assertNotContains('execute_tools', $names);

        foreach ($catalogue->classes() as $class) {
            $this->assertSame($class, $catalogue->classOf($class::NAME));
            $this->assertContains($class::ACCESS, ['read', 'write', 'secret'], $class::NAME);
            $this->assertContains($class::SCOPE, [McpTool::PROJECT, McpTool::ACCOUNT], $class::NAME);
            $this->assertNotSame('', $class::TOOLSET, $class::NAME);
            $this->assertSame('object', $class::definition()['inputSchema']['type'] ?? null, $class::NAME);
        }
        $this->assertNull($catalogue->classOf('widget_list'));
    }

    public function test_a_project_tool_requires_the_project_and_names_a_known_area(): void
    {
        foreach (app(McpToolCatalogue::class)->classes() as $class) {
            if ($class::SCOPE !== McpTool::PROJECT) {
                continue;
            }

            $this->assertContains('name', $class::definition()['inputSchema']['required'] ?? [], $class::NAME);
            $area = ApiPrivilegeMap::areaOfToolset($class::TOOLSET);
            $this->assertTrue(isset(ApiPrivilegeMap::AREAS[$area]) || in_array($area, ApiPrivilegeMap::OWNER_AREAS, true), $class::NAME);
        }
    }

    public function test_a_tool_that_cannot_be_undone_requires_confirm(): void
    {
        $catalogue = app(McpToolCatalogue::class);
        // What `tools/list` lists ({@see McpToolCatalogue::definitions()}), so a
        // catalogue without the gate fails on the missing `confirm`.
        $listed = array_column($catalogue->definitions(), null, 'name');
        $confirms = static fn (string $name): bool => in_array('confirm', $listed[$name]['inputSchema']['required'] ?? [], true);
        foreach ($catalogue->classes() as $class) {
            // Every removing DELETE, as the Engine's own MCP asks (ToolPolicy::requiresConfirmation()),
            // and a removing tool marked CONFIRMS; nothing else.
            $removes = $class::DELETES && ($class::METHOD === 'DELETE' || (\defined($class.'::CONFIRMS') && \constant($class.'::CONFIRMS') === true));
            $this->assertSame($removes, $confirms($class::NAME), $class::NAME);
        }
        foreach (['project_delete', 'backup_delete', 'backup_restore', 'file_delete', 'label_delete', 'wp_database_import', 'service_cancel'] as $name) {
            if ($catalogue->classOf($name) !== null) {
                $this->assertTrue($confirms($name), $name);
            }
        }
    }

    public function test_every_tool_on_a_delete_route_removes_and_requires_confirm(): void
    {
        foreach (app(McpToolCatalogue::class)->classes() as $class) {
            if ($class::METHOD === 'DELETE') {
                $this->assertTrue($class::DELETES, $class::NAME);
                $this->assertTrue($class::requiresConfirmation(), $class::NAME);
            }
        }
    }

    public function test_the_annotations_follow_the_access(): void
    {
        foreach (app(McpToolCatalogue::class)->classes() as $class) {
            $annotations = $class::definition()['annotations'];

            $this->assertSame($class::ACCESS !== 'write', $annotations['readOnlyHint'], $class::NAME);
            $this->assertSame($class::DELETES, $annotations['destructiveHint'], $class::NAME);
        }
    }
}
