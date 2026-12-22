<?php

namespace PanelAlpha\ClientArea\Tasks;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * The Engine's own message of a failed or cancelled task (`TaskResource`): `details.error`,
 * else the first `details.problems[].message`, else `details.reconciled`: why the Engine
 * closed a task whose worker died (a restart, a crash) and left no error.
 */
final class EngineTaskError
{
    /**
     * @param  array<string, mixed>  $task
     */
    public static function message(array $task): ?string
    {
        return self::ofDetails(Payload::object($task['details'] ?? null));
    }

    /**
     * @param  array<string, mixed>  $details  the task's `details`
     */
    public static function ofDetails(array $details): ?string
    {
        $error = Payload::nullableString($details['error'] ?? null);
        if ($error !== null && $error !== '') {
            return $error;
        }

        foreach (Payload::objects($details['problems'] ?? null) as $problem) {
            $message = Payload::nullableString($problem['message'] ?? null);
            if ($message !== null && $message !== '') {
                return $message;
            }
        }

        $interrupted = Payload::nullableString($details['reconciled'] ?? null);

        return $interrupted === '' ? null : $interrupted;
    }
}
