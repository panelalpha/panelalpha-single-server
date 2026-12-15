<?php

namespace PanelAlpha\ApiKeys;

use InvalidArgumentException;

/**
 * What a key may do, read off its Sanctum abilities: the one class that knows
 * this vocabulary, so every gate and every screen reads it the same way.
 *
 * - `api` and `mcp` are the surfaces the key works on, the REST API and the
 *   MCP server;
 * - `api:<VERB /path>` limits REST to those operations ({@see Operation}),
 *   `mcp:<tool>` limits MCP to those tools; no entry of a prefix is no limit;
 * - `project` marks the key as limited to some projects, `project:<name>`
 *   names each (the marker tells a key limited to no project from one with no
 *   limit);
 * - `*`, and an empty list, are everything: both surfaces, no limit.
 *
 * Any other entry is the application's own (an admin key's `read-only`, its
 * `permission:<name>`): kept as it is through every change here
 * ({@see entries()}, {@see with()}).
 *
 * Immutable: every change answers a new instance; {@see list()} is what the
 * key stores.
 */
final class Abilities
{
    public const string API = 'api';

    public const string MCP = 'mcp';

    /** @var list<string> */
    public const array SURFACES = [self::API, self::MCP];

    /** Sanctum's own "everything": both surfaces, no limit. */
    public const string EVERYTHING = '*';

    /** `api:GET /projects/{username}` */
    public const string OPERATION_PREFIX = 'api:';

    /** `mcp:project_list` */
    public const string TOOL_PREFIX = 'mcp:';

    /** Marks a key limited to some projects, even to none. */
    public const string PROJECT_SCOPE = 'project';

    /** `project:alice` */
    public const string PROJECT_PREFIX = 'project:';

    /** @param list<string> $entries */
    private function __construct(private readonly array $entries) {}

    public static function of(ApiKey $key): self
    {
        return self::fromList(is_array($key->abilities) ? $key->abilities : []);
    }

    /**
     * @param  array<array-key, mixed>  $entries
     */
    public static function fromList(array $entries): self
    {
        return new self(array_values(array_unique(array_filter($entries, 'is_string'))));
    }

    /**
     * A key's abilities from its parts.
     *
     * @param  list<string>  $surfaces  {@see API}, {@see MCP}
     * @param  list<string>|null  $operations  the REST operations it may call; null for every one
     * @param  list<string>|null  $tools  the MCP tools it may call; null for every one
     * @param  list<string>|null  $projects  the projects it may reach; null for every one, [] for none
     * @param  list<string>  $own  the application's own entries
     *
     * @throws InvalidArgumentException for an empty operation or tool limit, which would read as none
     */
    public static function build(array $surfaces, ?array $operations = null, ?array $tools = null, ?array $projects = null, array $own = []): self
    {
        return self::fromList(array_values(array_intersect(self::SURFACES, $surfaces)))
            ->withOperations($operations)
            ->withTools($tools)
            ->withProjects($projects)
            ->withOwn($own);
    }

    /**
     * What the key stores.
     *
     * @return list<string>
     */
    public function list(): array
    {
        return $this->entries;
    }

    public function isEverything(): bool
    {
        return $this->entries === [] || in_array(self::EVERYTHING, $this->entries, true);
    }

    /**
     * Whether the key works on a surface.
     */
    public function onSurface(string $surface): bool
    {
        return $this->isEverything() || in_array($surface, $this->entries, true);
    }

    /**
     * The REST operations the key is limited to; null for every one.
     *
     * @return list<string>|null
     */
    public function operations(): ?array
    {
        return $this->isEverything() ? null : $this->prefixed(self::OPERATION_PREFIX);
    }

    /**
     * The MCP tools the key is limited to; null for every one.
     *
     * @return list<string>|null
     */
    public function tools(): ?array
    {
        return $this->isEverything() ? null : $this->prefixed(self::TOOL_PREFIX);
    }

    /**
     * The projects the key is limited to; null for every one.
     *
     * @return list<string>|null
     */
    public function projects(): ?array
    {
        if ($this->isEverything() || ! in_array(self::PROJECT_SCOPE, $this->entries, true)) {
            return null;
        }

        return $this->prefixed(self::PROJECT_PREFIX) ?? [];
    }

    public function allowsOperation(string $operation): bool
    {
        $operations = $this->operations();

        return $operations === null || in_array($operation, $operations, true);
    }

    public function allowsTool(string $tool): bool
    {
        $tools = $this->tools();

        return $tools === null || in_array($tool, $tools, true);
    }

    public function reachesProject(string $project): bool
    {
        $projects = $this->projects();

        return $projects === null || in_array($project, $projects, true);
    }

    /**
     * The application's own entries of a prefix (`permission:`), without it.
     *
     * @return list<string>
     */
    public function entries(string $prefix): array
    {
        return $this->prefixed($prefix) ?? [];
    }

    public function has(string $entry): bool
    {
        return in_array($entry, $this->entries, true);
    }

    /**
     * @param  list<string>|null  $operations
     *
     * @throws InvalidArgumentException for an empty limit
     */
    public function withOperations(?array $operations): self
    {
        return $this->withLimit(self::OPERATION_PREFIX, $operations);
    }

    /**
     * @param  list<string>|null  $tools
     *
     * @throws InvalidArgumentException for an empty limit
     */
    public function withTools(?array $tools): self
    {
        return $this->withLimit(self::TOOL_PREFIX, $tools);
    }

    /**
     * @param  list<string>|null  $projects  null for every project, [] for none
     */
    public function withProjects(?array $projects): self
    {
        $kept = array_filter($this->core(), static fn (string $entry): bool => $entry !== self::PROJECT_SCOPE && ! str_starts_with($entry, self::PROJECT_PREFIX));
        if ($projects === null) {
            return self::fromList([...$kept, ...$this->own()]);
        }

        return self::fromList([...$kept, self::PROJECT_SCOPE, ...array_map(static fn (string $project): string => self::PROJECT_PREFIX.$project, $projects), ...$this->own()]);
    }

    /**
     * The same key with the application's own entries replaced.
     *
     * @param  list<string>  $own
     */
    public function withOwn(array $own): self
    {
        foreach ($own as $entry) {
            if (self::isCore($entry)) {
                throw new InvalidArgumentException("`{$entry}` is a core ability, not the application's own.");
            }
        }

        return self::fromList([...$this->core(), ...$own]);
    }

    /**
     * The application's own entries, as stored.
     *
     * @return list<string>
     */
    public function own(): array
    {
        return array_values(array_filter($this->entries, static fn (string $entry): bool => ! self::isCore($entry)));
    }

    /**
     * @param  list<string>|null  $limit
     *
     * @throws InvalidArgumentException
     */
    private function withLimit(string $prefix, ?array $limit): self
    {
        if ($limit === []) {
            throw new InvalidArgumentException('An empty limit would be stored as no limit at all; revoke the key instead.');
        }

        $kept = array_filter($this->core(), static fn (string $entry): bool => ! str_starts_with($entry, $prefix));
        $added = $limit === null ? [] : array_map(static fn (string $entry): string => $prefix.$entry, $limit);

        return self::fromList([...$kept, ...$added, ...$this->own()]);
    }

    /**
     * @return list<string>
     */
    private function core(): array
    {
        return array_values(array_filter($this->entries, self::isCore(...)));
    }

    private static function isCore(string $entry): bool
    {
        return in_array($entry, [...self::SURFACES, self::EVERYTHING, self::PROJECT_SCOPE], true)
            || str_starts_with($entry, self::OPERATION_PREFIX)
            || str_starts_with($entry, self::TOOL_PREFIX)
            || str_starts_with($entry, self::PROJECT_PREFIX);
    }

    /**
     * @return list<string>|null null when no entry has the prefix
     */
    private function prefixed(string $prefix): ?array
    {
        $found = [];
        foreach ($this->entries as $entry) {
            if (str_starts_with($entry, $prefix)) {
                $found[] = substr($entry, strlen($prefix));
            }
        }

        return $found === [] ? null : $found;
    }
}
