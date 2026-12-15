<?php

namespace PanelAlpha\AiConsole\Mcp;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Client\Primitives\Tool as McpToolPrimitive;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * `task_wait`: waits for an Engine task (a deploy, a rebuild, a create) to end
 * and answers its final state, so a long task costs the agent one step
 * instead of a step per `task_get`. It reads the task with the server's own
 * `task_get`, with the user's key (directly, or through `execute_tools` when
 * the server did not load `task_get`), so the key's checks apply.
 */
final class TaskWaitTool implements Tool
{
    public const string NAME = 'task_wait';

    /** The states a task ends in. */
    private const array FINAL = ['completed', 'failed', 'cancelled', 'canceled'];

    private const int DEFAULT_SECONDS = 120;

    private const int MAX_SECONDS = 300;

    /**
     * @param  Closure(array<string, mixed>): string  $taskGet  task_get's arguments => its answer's text
     * @param  (Closure(int): void)|null  $sleep  seconds => waits (tests pass one that does not)
     */
    public function __construct(private readonly Closure $taskGet, private readonly ?Closure $sleep = null) {}

    /**
     * The tool over the MCP tools: null when the server offers neither
     * `task_get` nor `execute_tools`.
     *
     * @param  list<McpToolPrimitive>  $loaded
     */
    public static function over(array $loaded): ?self
    {
        $byName = [];
        foreach ($loaded as $tool) {
            $byName[$tool->name] = $tool;
        }

        if (isset($byName['task_get'])) {
            $taskGet = $byName['task_get'];

            return new self(static fn (array $arguments): string => self::text($taskGet->call($arguments)->content));
        }

        if (isset($byName[ConsoleMcpTool::EXECUTE_TOOLS])) {
            $execute = $byName[ConsoleMcpTool::EXECUTE_TOOLS];

            return new self(static function (array $arguments) use ($execute): string {
                $result = self::firstResult(json_decode(self::text($execute->call(['calls' => [['name' => 'task_get', 'arguments' => $arguments]]])->content), true));

                return self::text($result['content'] ?? []);
            });
        }

        return null;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Wait for an Engine task (from a create, deploy, rebuild, git pull…) to end and answer its final state, '
            .'like task_get. Use it instead of calling task_get again and again: one call waits up to `seconds` '
            .'(default '.self::DEFAULT_SECONDS.', max '.self::MAX_SECONDS.'). If it answers `still_running`, call it again or tell the user.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The task id the create/deploy/rebuild answered.')->required(),
            'seconds' => $schema->integer()->description('How long to wait at most (1-'.self::MAX_SECONDS.').'),
        ];
    }

    public function handle(Request $request): string
    {
        $id = Payload::int($request['id'] ?? null);
        if ($id === null || $id <= 0) {
            return (string) json_encode(['error' => 'Give the task id.']);
        }
        $seconds = max(1, min(self::MAX_SECONDS, Payload::int($request['seconds'] ?? null) ?? self::DEFAULT_SECONDS));
        $deadline = time() + $seconds;
        $sleep = $this->sleep ?? static function (int $wait): void {
            sleep($wait);
        };

        $answer = '';
        $waited = 0;
        while (true) {
            try {
                $answer = ($this->taskGet)(['id' => $id]);
            } catch (Throwable $e) {
                return (string) json_encode(['error' => 'The task could not be read: '.$e->getMessage()]);
            }

            $status = self::statusIn($answer);
            if ($status === null || in_array($status, self::FINAL, true)) {
                return $answer;
            }
            if (time() + 3 > $deadline || $waited + 3 > $seconds) {
                return (string) json_encode(['still_running' => true, 'status' => $status, 'waited_seconds' => $waited, 'task' => json_decode($answer, true) ?? $answer]);
            }

            $sleep(3);
            $waited += 3;
        }
    }

    /** The task's state in a task_get answer (`{status: 200, data: {data: {status}}}` or a bare task). */
    public static function statusIn(string $answer): ?string
    {
        $decoded = json_decode($answer, true);
        if (! is_array($decoded)) {
            return null;
        }
        $data = Payload::objects([$decoded['data'] ?? null])[0] ?? [];
        $task = Payload::objects([$data['data'] ?? null])[0] ?? [];
        $status = Payload::nullableString($task['status'] ?? null)
            ?? Payload::nullableString($data['status'] ?? null)
            ?? Payload::nullableString($decoded['status'] ?? null);

        return $status === null ? null : strtolower($status);
    }

    /**
     * The first result of an `execute_tools` answer (`{ok, results: [{name, content}]}`).
     *
     * @return array<string, mixed>
     */
    private static function firstResult(mixed $answer): array
    {
        return is_array($answer) ? (Payload::objects($answer['results'] ?? null)[0] ?? []) : [];
    }

    /**
     * The text of an MCP answer's content.
     *
     * @param  array<array-key, mixed>|mixed  $content
     */
    private static function text(mixed $content): string
    {
        $parts = [];
        foreach (Payload::objects($content) as $item) {
            if (($item['type'] ?? null) === 'text') {
                $parts[] = Payload::string($item['text'] ?? '');
            }
        }

        return implode("\n", $parts);
    }
}
