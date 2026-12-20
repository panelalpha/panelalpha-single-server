<?php

namespace PanelAlpha\ApiLogs;

use Throwable;

/**
 * The one writer of the API activity log: every REST and MCP entry point
 * hands it the row's columns ({@see ApiActivityLog}) once the call is
 * answered. The strings are cut to their columns (an empty project, action
 * or error message is stored as null) and a negative duration is 0, so a
 * writer never fails on a long value.
 *
 * Metadata only: a writer never passes a header, the bearer, a body, the
 * query string or a tool argument other than the project.
 */
final class ApiActivityRecorder
{
    /** @var array<string, int> */
    private const array LENGTHS = [
        'token_name' => 255,
        'actor_name' => 255,
        'actor_email' => 255,
        'project' => 255,
        'action' => 255,
        'method' => 10,
        'path' => 2048,
        'error_message' => 500,
        'ip' => 45,
    ];

    /** Empty means unknown for these. */
    private const array NULLABLE = ['project', 'action', 'error_message'];

    /**
     * Best effort: a failed write is reported and never breaks the answer.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function record(array $attributes): void
    {
        try {
            ApiActivityLog::query()->create(self::normalized($attributes));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function normalized(array $attributes): array
    {
        foreach (self::LENGTHS as $column => $length) {
            $value = $attributes[$column] ?? null;
            if (! is_string($value)) {
                continue;
            }
            $attributes[$column] = $value === '' && in_array($column, self::NULLABLE, true) ? null : mb_substr($value, 0, $length);
        }

        if (isset($attributes['duration_ms']) && is_int($attributes['duration_ms'])) {
            $attributes['duration_ms'] = max(0, $attributes['duration_ms']);
        }

        return $attributes;
    }
}
