<?php

namespace PanelAlpha\ClientArea\UserApi;

use stdClass;

/**
 * How the panel reads an Engine MCP server's answer to one JSON-RPC request of
 * its own (id {@see self::REQUEST_ID}): the admin API's server tools send
 * theirs this way. The Engine answers JSON or Server-Sent Events; either is
 * read whole and the response to the request returned. No user's call is
 * sent to an Engine's MCP server: every user tool is the panel's.
 */
final class EngineMcpCalls
{
    public const string UNREACHABLE = 'The server cannot be reached right now. Try again in a moment.';

    /** The Engine took the call but did not answer within the time a tool call may take. */
    public const string STILL_RUNNING = 'The server did not finish within the time a tool call may take. The work may still be running there and its output is not available here: check its result before you run it again.';

    /** The id of the panel's request; each call is its own HTTP request. */
    public const int REQUEST_ID = 1;

    /**
     * The response to the panel's request (id {@see self::REQUEST_ID}) in a
     * JSON or SSE answer.
     */
    public static function response(string $answer, string $contentType): ?stdClass
    {
        $payloads = str_contains(strtolower($contentType), 'text/event-stream') ? self::eventData($answer) : [$answer];

        foreach ($payloads as $payload) {
            foreach (EngineMcpAnswer::messages(json_decode($payload, false)) as $message) {
                if (($message->id ?? null) === self::REQUEST_ID && (isset($message->result) || isset($message->error))) {
                    return $message;
                }
            }
        }

        return null;
    }

    /**
     * The `data` of each Server-Sent Event.
     *
     * @return list<string>
     */
    private static function eventData(string $stream): array
    {
        $events = [];
        foreach (preg_split('/\r?\n\r?\n/', $stream) ?: [] as $event) {
            $data = [];
            foreach (preg_split('/\r?\n/', $event) ?: [] as $line) {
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
}
