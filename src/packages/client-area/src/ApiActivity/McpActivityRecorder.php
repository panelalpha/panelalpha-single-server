<?php

namespace PanelAlpha\ClientArea\ApiActivity;

use Illuminate\Http\Request;
use PanelAlpha\ApiLogs\ApiActivityLog;
use PanelAlpha\ApiLogs\ApiActivityRecorder;
use PanelAlpha\ClientArea\Models\McpToken;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The panel's log of MCP tool calls through `<panel>/mcp`: one row per
 * JSON-RPC `tools/call` in a request (initialize, tools/list and the other
 * methods are not logged), written once the Engine's answer has streamed.
 *
 * The outcome is read from the first {@see self::INSPECTED_BYTES} of the
 * answer, JSON or Server-Sent Events: an `error` or a result with `isError`
 * is an error, with its message; an answer that cannot be matched to the call
 * is a success when the HTTP status is 2xx.
 *
 * Only the tool name and the project argument are kept, never the other
 * arguments, the bearer or a body.
 */
final class McpActivityRecorder
{
    /** The request attribute an OAuth connection's client name travels in (set by the OAuth bearer swap). */
    public const string OAUTH_CLIENT = 'panelalpha.mcp.oauth_client';

    public const int INSPECTED_BYTES = 262144;

    public function __construct(private readonly ApiActivityRecorder $recorder) {}

    /**
     * The tool calls of a JSON-RPC request or batch.
     *
     * @return list<array{id: string|null, tool: string, project: string|null}>
     */
    public static function toolCalls(Request $request): array
    {
        $calls = [];
        foreach (self::batch(json_decode($request->getContent(), true)) as $message) {
            if (($message['method'] ?? null) !== 'tools/call') {
                continue;
            }
            $params = Payload::object($message['params'] ?? null);
            $tool = Payload::nullableString($params['name'] ?? null);
            if ($tool === null || $tool === '') {
                continue;
            }
            $calls[] = [
                'id' => self::idKey($message['id'] ?? null),
                'tool' => mb_substr($tool, 0, 255),
                'project' => self::project(Payload::object($params['arguments'] ?? null)),
            ];
        }

        return $calls;
    }

    /**
     * What a refused MCP request asked for, for its log row: the tool of its
     * first `tools/call`, else the JSON-RPC method of its first message;
     * null for a request without one (`GET /mcp/check`).
     */
    public static function refusedAction(Request $request): ?string
    {
        $calls = self::toolCalls($request);
        if ($calls !== []) {
            return $calls[0]['tool'];
        }

        $method = Payload::nullableString((self::batch(json_decode($request->getContent(), true))[0] ?? [])['method'] ?? null);

        return $method === null || $method === '' ? null : mb_substr($method, 0, 255);
    }

    /**
     * Best effort ({@see ApiActivityRecorder}): a failed write is reported
     * and never breaks the answer.
     *
     * @param  list<array{id: string|null, tool: string, project: string|null}>  $calls
     */
    public function record(Request $request, McpToken $token, array $calls, int $httpStatus, string $contentType, string $answer, int $durationMs): void
    {
        $messages = self::messages($answer, $contentType);
        $client = Payload::nullableString($request->attributes->get(self::OAUTH_CLIENT));
        foreach ($calls as $call) {
            [$status, $error] = self::outcome($call['id'] === null ? null : ($messages[$call['id']] ?? null), $httpStatus);
            $this->recorder->record([
                'kind' => ApiActivityLog::KIND_MCP,
                'token_type' => $client === null ? ApiActivityLog::TOKEN_MCP : ApiActivityLog::TOKEN_OAUTH,
                'token_id' => $token->id,
                'token_name' => $client ?? $token->name,
                'user_id' => $token->user_id,
                'engine_id' => $token->engine_id,
                'project' => $call['project'],
                'action' => $call['tool'],
                'status' => $status,
                'error_message' => $error,
                'duration_ms' => $durationMs,
                'ip' => $request->ip(),
            ]);
        }
    }

    /**
     * The messages of a decoded JSON-RPC message or batch.
     *
     * @return list<array<string, mixed>>
     */
    private static function batch(mixed $decoded): array
    {
        if (! is_array($decoded)) {
            return [];
        }

        return array_is_list($decoded) ? Payload::objects($decoded) : [Payload::object($decoded)];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private static function project(array $arguments): ?string
    {
        foreach (['project', 'username'] as $key) {
            $value = Payload::nullableString($arguments[$key] ?? null);
            if ($value !== null && $value !== '') {
                return mb_substr($value, 0, 255);
            }
        }

        return null;
    }

    /**
     * The answer's JSON-RPC responses by id.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function messages(string $answer, string $contentType): array
    {
        $payloads = str_contains(strtolower($contentType), 'text/event-stream') ? self::eventData($answer) : [$answer];

        $messages = [];
        foreach ($payloads as $payload) {
            foreach (self::batch(json_decode($payload, true)) as $message) {
                $id = self::idKey($message['id'] ?? null);
                if ($id !== null) {
                    $messages[$id] = $message;
                }
            }
        }

        return $messages;
    }

    /**
     * The `data` of each Server-Sent Event.
     *
     * @return list<string>
     */
    private static function eventData(string $stream): array
    {
        $events = [];
        foreach (self::split('/\r?\n\r?\n/', $stream) as $event) {
            $data = [];
            foreach (self::split('/\r?\n/', $event) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $data[] = ltrim(substr($line, 5), ' ');
                }
            }
            if ($data !== []) {
                $events[] = implode("\n", $data);
            }
        }

        return $events;
    }

    /**
     * @param  non-empty-string  $pattern
     * @return list<string>
     */
    private static function split(string $pattern, string $subject): array
    {
        $parts = preg_split($pattern, $subject);

        return $parts === false ? [] : $parts;
    }

    /**
     * @param  array<string, mixed>|null  $message
     * @return array{0: string, 1: string|null}
     */
    private static function outcome(?array $message, int $httpStatus): array
    {
        if ($message === null) {
            return [$httpStatus >= 200 && $httpStatus < 300 ? 'success' : 'error', null];
        }

        if (is_array($message['error'] ?? null)) {
            return ['error', Payload::nullableString(Payload::object($message['error'])['message'] ?? null)];
        }

        $result = Payload::object($message['result'] ?? null);
        if (($result['isError'] ?? false) === true) {
            return ['error', self::text($result)];
        }

        return ['success', null];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private static function text(array $result): ?string
    {
        foreach (Payload::objects($result['content'] ?? null) as $content) {
            if (($content['type'] ?? null) === 'text') {
                return Payload::nullableString($content['text'] ?? null);
            }
        }

        return null;
    }

    private static function idKey(mixed $id): ?string
    {
        return is_int($id) || is_string($id) ? (is_int($id) ? 'i:' : 's:').$id : null;
    }
}
