<?php

namespace PanelAlpha\ClientArea\UserApi;

use PanelAlpha\ClientArea\Support\Payload;
use stdClass;

/**
 * The panel's tool search pair on `<panel>/mcp` ({@see McpRouter}):
 * `search_tools` finds tools among every tool the token reaches, and
 * `execute_tools` runs a list of them. `tools/list` names only the everyday
 * tools; this is how a client finds the rest.
 *
 * The search ranks as laravel/mcp's `ToolSearch` does, which the Engine's own
 * search uses: every query term found in a tool's name scores 4, in its
 * description 2, in its input schema 1, and a query that is exactly the
 * name's words 8 more; an empty query browses every tool in order. A page
 * stops at {@see LIMIT_MAX} tools or {@see OUTPUT_BYTES} of JSON, whichever
 * comes first, and `nextOffset` follows it.
 */
final class McpToolSearch
{
    /** @var list<string> */
    public const array NAMES = ['search_tools', 'execute_tools'];

    public const int LIMIT_DEFAULT = 10;

    public const int LIMIT_MAX = 50;

    public const int MAX_CALLS = 25;

    public const int OUTPUT_BYTES = 65536;

    public static function isSearchPair(string $tool): bool
    {
        return in_array($tool, self::NAMES, true);
    }

    /**
     * The pair as `tools/list` describes it; `search_tools` names the areas
     * (the first word of each tool name) the token reaches.
     *
     * @param  list<string>  $names  the tools the token reaches
     * @return list<array<string, mixed>>
     */
    public static function definitions(array $names): array
    {
        $areas = array_values(array_unique(array_map(static fn (string $name): string => explode('_', $name, 2)[0], $names)));
        sort($areas);

        return [
            [
                'name' => 'search_tools',
                'title' => 'Search Tools',
                'description' => 'Search the tools available through execute_tools. Returns exact tool names, descriptions, and complete input schemas. '
                    .'An empty query browses every tool; when hasMore is true, call again with offset set to nextOffset for the rest. '
                    .'Tool names begin with: '.implode(', ', $areas).'.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'maxLength' => 4096, 'description' => 'Words to look for in tool names, descriptions and arguments.'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::LIMIT_MAX, 'description' => 'Tools per page. Defaults to '.self::LIMIT_DEFAULT.'.'],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Results to skip: the nextOffset of the previous page. Defaults to 0.'],
                    ],
                ],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'execute_tools',
                'title' => 'Execute Tools',
                'description' => 'Execute one or more independent tools in order. Pass {"calls":[{"name":"tool_name","arguments":{"key":"value"}}]} using exact names and arguments returned by search_tools. '
                    .'Execution stops on the first error. If a call depends on a previous result, invoke execute_tools again with a new calls array.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'calls' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => self::MAX_CALLS,
                            'description' => 'Independent tool calls to execute in order.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The exact tool name returned by search_tools.'],
                                    'arguments' => ['type' => 'object', 'description' => 'Arguments matching the tool input schema.'],
                                ],
                                'required' => ['name'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required' => ['calls'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true],
            ],
        ];
    }

    /**
     * One page of the tools that match: `{ok, tools, hasMore, nextOffset?}`,
     * each tool as `{name, description, inputSchema, annotations?}`.
     *
     * @param  list<array<string, mixed>|stdClass>  $tools  as `tools/list` describes them
     * @param  array<string, mixed>  $arguments  `{query?, limit?, offset?}`
     * @return array<string, mixed>
     *
     * @throws UserApiRefusal when an argument is not one the search takes
     */
    public function search(array $tools, array $arguments): array
    {
        $query = $arguments['query'] ?? '';
        if (! is_string($query) || mb_strlen($query) > 4096) {
            throw new UserApiRefusal(422, 'Pass `query` as text of at most 4096 characters.');
        }
        $limit = self::integer($arguments, 'limit', self::LIMIT_DEFAULT);
        $offset = self::integer($arguments, 'offset', 0);
        if ($limit < 1 || $limit > self::LIMIT_MAX || $offset < 0) {
            throw new UserApiRefusal(422, 'Pass `limit` from 1 to '.self::LIMIT_MAX.' and `offset` from 0.');
        }

        $ranked = self::ranked(array_map(self::described(...), $tools), self::terms($query));
        $page = [];
        $size = self::size(['ok' => true, 'tools' => [], 'hasMore' => false, 'nextOffset' => PHP_INT_MAX]);
        foreach (array_slice($ranked, $offset, $limit) as $tool) {
            $size += self::size($tool) + 1;
            if ($size > self::OUTPUT_BYTES && $page !== []) {
                break;
            }
            $page[] = $tool;
        }

        $next = $offset + count($page);
        $hasMore = $next < count($ranked);

        return ['ok' => true, 'tools' => $page, 'hasMore' => $hasMore, ...$hasMore ? ['nextOffset' => $next] : []];
    }

    /**
     * @param  list<array{name: string, description: string, inputSchema: mixed, annotations?: array<string, mixed>}>  $tools
     * @param  list<string>  $terms
     * @return list<array{name: string, description: string, inputSchema: mixed, annotations?: array<string, mixed>}>
     */
    private static function ranked(array $tools, array $terms): array
    {
        $scored = [];
        foreach ($tools as $index => $tool) {
            $name = mb_strtolower($tool['name']);
            $description = mb_strtolower($tool['description']);
            $schema = mb_strtolower((string) json_encode($tool['inputSchema'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
            $score = $terms !== [] && $terms === self::terms($name) ? 8 : 0;
            foreach ($terms as $term) {
                $score += (str_contains($name, $term) ? 4 : 0) + (str_contains($description, $term) ? 2 : 0) + (str_contains($schema, $term) ? 1 : 0);
            }
            if ($terms === [] || $score > 0) {
                $scored[] = ['index' => $index, 'score' => $score, 'tool' => $tool];
            }
        }
        usort($scored, static fn (array $left, array $right): int => $right['score'] <=> $left['score'] ?: $left['index'] <=> $right['index']);

        return array_column($scored, 'tool');
    }

    /**
     * A tool as the search answers it.
     *
     * @param  array<string, mixed>|stdClass  $tool
     * @return array{name: string, description: string, inputSchema: mixed, annotations?: array<string, mixed>}
     */
    private static function described(array|stdClass $tool): array
    {
        // The schema is decoded without `assoc`, so an empty `properties` object stays `{}` (a JSON Schema), as
        // `tools/list` answers it.
        $raw = json_decode((string) json_encode($tool));
        $tool = Payload::object(json_decode((string) json_encode($tool), true));
        $described = [
            'name' => Payload::string($tool['name'] ?? null),
            'description' => Payload::string($tool['description'] ?? null),
            'inputSchema' => $raw instanceof stdClass && isset($raw->inputSchema) ? $raw->inputSchema : ['type' => 'object', 'properties' => new stdClass],
        ];
        $annotations = Payload::object($tool['annotations'] ?? null);
        if ($annotations !== []) {
            $described['annotations'] = $annotations;
        }

        return $described;
    }

    /**
     * @return list<string>
     */
    private static function terms(string $text): array
    {
        return array_values(array_filter(
            preg_split('/[^\pL\pN]+/u', mb_strtolower($text)) ?: [],
            static fn (string $term): bool => $term !== '',
        ));
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @throws UserApiRefusal
     */
    private static function integer(array $arguments, string $key, int $default): int
    {
        $value = $arguments[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (! is_int($value)) {
            throw new UserApiRefusal(422, "Pass `{$key}` as a whole number.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $output
     */
    private static function size(array $output): int
    {
        return strlen((string) json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
