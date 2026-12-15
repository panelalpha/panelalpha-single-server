<?php

namespace Tests\Unit\ApiKeys;

use InvalidArgumentException;
use PanelAlpha\ApiKeys\Abilities;
use PHPUnit\Framework\TestCase;

/**
 * {@see Abilities}: the one vocabulary of a key's Sanctum abilities, the
 * Engine's own (`api`, `mcp`, `api:<op>`, `mcp:<tool>`, `project`,
 * `project:<name>`, `*`), with the application's own entries kept through
 * every change.
 */
final class AbilitiesTest extends TestCase
{
    public function test_a_key_with_no_limit_reaches_everything_on_its_surface(): void
    {
        $rest = Abilities::build([Abilities::API]);

        $this->assertSame(['api'], $rest->list());
        $this->assertTrue($rest->onSurface(Abilities::API));
        $this->assertFalse($rest->onSurface(Abilities::MCP));
        $this->assertNull($rest->operations());
        $this->assertNull($rest->projects());
        $this->assertTrue($rest->allowsOperation('DELETE /projects/{application}'));
        $this->assertTrue($rest->reachesProject('alice'));
    }

    public function test_star_and_an_empty_list_are_everything_as_sanctum_reads_them(): void
    {
        foreach ([['*'], []] as $entries) {
            $abilities = Abilities::fromList($entries);
            $this->assertTrue($abilities->onSurface(Abilities::API));
            $this->assertTrue($abilities->onSurface(Abilities::MCP));
            $this->assertNull($abilities->operations());
            $this->assertNull($abilities->tools());
            $this->assertNull($abilities->projects());
        }
    }

    public function test_limits_name_operations_tools_and_projects(): void
    {
        $abilities = Abilities::build([Abilities::API, Abilities::MCP], ['GET /labels'], ['project_list'], ['alice', 'bob']);

        $this->assertSame(['api', 'mcp', 'api:GET /labels', 'mcp:project_list', 'project', 'project:alice', 'project:bob'], $abilities->list());
        $this->assertSame(['GET /labels'], $abilities->operations());
        $this->assertTrue($abilities->allowsOperation('GET /labels'));
        $this->assertFalse($abilities->allowsOperation('POST /labels'));
        $this->assertTrue($abilities->allowsTool('project_list'));
        $this->assertFalse($abilities->allowsTool('project_delete'));
        $this->assertSame(['alice', 'bob'], $abilities->projects());
        $this->assertFalse($abilities->reachesProject('carol'));
    }

    public function test_a_key_limited_to_no_project_is_told_from_one_with_no_limit(): void
    {
        $none = Abilities::build([Abilities::API], null, null, []);

        $this->assertSame(['api', 'project'], $none->list());
        $this->assertSame([], $none->projects());
        $this->assertFalse($none->reachesProject('alice'));
        $this->assertNull($none->withProjects(null)->projects());
    }

    public function test_an_empty_operation_limit_is_refused_rather_than_read_as_none(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Abilities::build([Abilities::API], []);
    }

    public function test_the_applications_own_entries_survive_every_change(): void
    {
        $abilities = Abilities::build([Abilities::API], ['GET /users'], null, null, ['read-only', 'permission:users.view']);

        $changed = $abilities->withOperations(['GET /admins'])->withProjects(['alice'])->withOperations(null);

        $this->assertSame(['read-only', 'permission:users.view'], $changed->own());
        $this->assertTrue($changed->has('read-only'));
        $this->assertSame(['users.view'], $changed->entries('permission:'));
        $this->assertNull($changed->operations());
        $this->assertSame(['alice'], $changed->projects());
        $this->assertSame(['api', 'project', 'project:alice'], array_values(array_diff($changed->list(), $changed->own())));
    }

    public function test_a_core_entry_is_never_the_applications_own(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Abilities::build([Abilities::API])->withOwn(['api:GET /labels']);
    }
}
