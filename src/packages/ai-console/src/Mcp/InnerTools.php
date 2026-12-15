<?php

namespace PanelAlpha\AiConsole\Mcp;

use Laravel\Mcp\Client\Primitives\Tool as McpToolPrimitive;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * Whether a tool the server's `execute_tools` runs is destructive. The server
 * loads only a short list of tools at first, so `execute_tools` reaches tools
 * whose annotations the console never saw: they are read from the server's
 * own `search_tools` answer (it carries each tool's `annotations`), once per
 * run. A tool the console cannot confirm counts as destructive, so a call it
 * cannot judge waits for the user's Approve.
 */
final class InnerTools
{
    /** The meta tool that finds tools by query, with their annotations. */
    public const SEARCH_TOOLS = 'search_tools';

    /** @var array<string, bool> tool name => destructive */
    private array $known = [];

    private ?McpToolPrimitive $search = null;

    /**
     * @param  list<McpToolPrimitive>  $loaded  the tools the server listed
     */
    public function __construct(array $loaded)
    {
        foreach ($loaded as $tool) {
            $this->known[$tool->name] = self::isDestructive($tool->annotations);
            if ($tool->name === self::SEARCH_TOOLS) {
                $this->search = $tool;
            }
        }
    }

    public function destructive(string $name): bool
    {
        if (! array_key_exists($name, $this->known)) {
            $this->lookUp($name);
        }

        // Still unknown: the server did not describe it, so it asks.
        return $this->known[$name] ?? true;
    }

    private function lookUp(string $name): void
    {
        if ($this->search === null) {
            return;
        }

        try {
            $result = $this->search->call(['query' => str_replace('_', ' ', $name), 'limit' => 10]);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        foreach ($result->content as $item) {
            if (($item['type'] ?? null) !== 'text') {
                continue;
            }
            foreach (self::toolsIn(json_decode(Payload::string($item['text'] ?? ''), true)) as $tool) {
                $found = Payload::nullableString($tool['name'] ?? null);
                if ($found !== null && $found !== '') {
                    $this->known[$found] = self::isDestructive(Payload::objects([$tool['annotations'] ?? []])[0] ?? []);
                }
            }
        }
    }

    /**
     * The tools of a `search_tools` answer (`{ok, tools: [...]}`).
     *
     * @return list<array<string, mixed>>
     */
    private static function toolsIn(mixed $answer): array
    {
        return is_array($answer) ? Payload::objects($answer['tools'] ?? null) : [];
    }

    /**
     * @param  array<array-key, mixed>  $annotations
     */
    private static function isDestructive(array $annotations): bool
    {
        return ($annotations['destructiveHint'] ?? false) === true;
    }
}
