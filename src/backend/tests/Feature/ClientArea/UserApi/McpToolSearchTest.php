<?php

namespace Tests\Feature\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\McpToolSearch;
use PanelAlpha\ClientArea\UserApi\Tools\ServiceListTool;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use Tests\TestCase;

/**
 * The panel's `search_tools` ranking and paging ({@see McpToolSearch}).
 */
final class McpToolSearchTest extends TestCase
{
    public function test_a_tool_whose_name_is_the_query_ranks_first_then_name_description_and_schema_matches(): void
    {
        $tools = [
            self::tool('backup_list', 'List backups.', ['domain' => ['type' => 'string']]),
            self::tool('site_check', 'Check a domain.'),
            self::tool('domain_create', 'Add a domain.'),
            self::tool('domain_list', 'List domains.'),
        ];

        $page = (new McpToolSearch)->search($tools, ['query' => 'domain list']);

        $this->assertSame(['domain_list', 'backup_list', 'domain_create', 'site_check'], array_column($page['tools'], 'name'));
        $this->assertSame(['name', 'description', 'inputSchema'], array_keys($page['tools'][0]));
        $this->assertSame([], (new McpToolSearch)->search($tools, ['query' => 'mailbox'])['tools']);
    }

    public function test_an_empty_query_browses_in_order_and_pages_follow_next_offset(): void
    {
        $tools = array_map(static fn (int $i): array => self::tool("tool_{$i}", 'A tool.'), range(1, 5));

        $first = (new McpToolSearch)->search($tools, ['limit' => 2]);
        $last = (new McpToolSearch)->search($tools, ['limit' => 2, 'offset' => 4]);

        $this->assertSame([['tool_1', 'tool_2'], true, 2], [array_column($first['tools'], 'name'), $first['hasMore'], $first['nextOffset']]);
        $this->assertSame([['tool_5'], false], [array_column($last['tools'], 'name'), $last['hasMore']]);
        $this->assertArrayNotHasKey('nextOffset', $last);
    }

    public function test_a_page_stops_at_the_output_budget_but_always_holds_one_tool(): void
    {
        $long = str_repeat('x', McpToolSearch::OUTPUT_BYTES);
        $tools = [self::tool('big_one', $long), self::tool('big_two', $long)];

        $page = (new McpToolSearch)->search($tools, ['limit' => 50]);

        $this->assertSame([['big_one'], true, 1], [array_column($page['tools'], 'name'), $page['hasMore'], $page['nextOffset']]);
    }

    public function test_arguments_it_does_not_take_are_refused(): void
    {
        foreach ([['limit' => 0], ['limit' => 51], ['offset' => -1], ['limit' => '5'], ['query' => ['x']]] as $arguments) {
            try {
                (new McpToolSearch)->search([], $arguments);
                $this->fail('Refused: '.json_encode($arguments));
            } catch (UserApiRefusal $refusal) {
                $this->assertSame(422, $refusal->status);
            }
        }
    }

    public function test_a_tool_without_arguments_keeps_its_properties_an_object(): void
    {
        $tools = [
            ['name' => 'service_list', 'title' => 'List services', 'description' => 'List services.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass]],
            ServiceListTool::described(),
        ];

        $page = (new McpToolSearch)->search($tools, ['limit' => 50]);

        // `[]` is not a JSON Schema `properties`: a client that validates or walks the schema fails on the tool.
        foreach ($page['tools'] as $tool) {
            $this->assertStringContainsString('"properties":{}', (string) json_encode($tool['inputSchema']), $tool['name']);
        }
        $this->assertCount(2, $page['tools']);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function tool(string $name, string $description, array $properties = []): array
    {
        return ['name' => $name, 'title' => $name, 'description' => $description, 'inputSchema' => ['type' => 'object', 'properties' => $properties]];
    }
}
