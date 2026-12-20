<?php

namespace PanelAlpha\ClientArea\Tasks;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * What a finished Engine task warns about (`details.warnings`): sentences, or
 * `{code, message}` findings, one message each. The Engine's own words; the
 * notifier sanitises them before the Client Area sees them.
 */
final class EngineTaskWarnings
{
    /**
     * @param  array<string, mixed>  $task
     * @return list<string>
     */
    public static function of(array $task): array
    {
        $details = Payload::object($task['details'] ?? null);
        $messages = [];
        foreach (Payload::objectsOrStrings($details['warnings'] ?? null) as $warning) {
            $message = trim((string) (is_string($warning) ? $warning : Payload::nullableString($warning['message'] ?? null)));
            if ($message !== '') {
                $messages[] = $message;
            }
        }

        return $messages;
    }
}
