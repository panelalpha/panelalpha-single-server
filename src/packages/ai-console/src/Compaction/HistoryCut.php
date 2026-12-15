<?php

namespace PanelAlpha\AiConsole\Compaction;

use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;

/**
 * Where a history may be cut without breaking it for the provider: every kept
 * tool result still follows the assistant message that made its call, and the
 * kept history starts with a user message.
 */
final class HistoryCut
{
    /**
     * @param  list<Message>  $removed  the messages the summary replaces
     * @param  list<Message>  $kept  the messages still sent after it
     */
    private function __construct(
        public readonly array $removed,
        public readonly array $kept,
        public readonly int $userIndex,
        public readonly int $from,
    ) {}

    /**
     * The cut inside a running turn: everything before the turn's user message
     * and the turn's older steps go into the summary; the user message and the
     * last `$keepSteps` assistant steps (with their tool results) stay. Null
     * when there is nothing to remove.
     *
     * @param  list<Message>  $messages
     */
    public static function inRun(array $messages, int $keepSteps = 2): ?self
    {
        $userIndex = null;
        foreach ($messages as $index => $message) {
            if ($message->role === MessageRole::User) {
                $userIndex = $index;
            }
        }
        if ($userIndex === null) {
            return null;
        }

        $steps = [];
        foreach ($messages as $index => $message) {
            if ($index > $userIndex && $message->role === MessageRole::Assistant) {
                $steps[] = $index;
            }
        }

        $keepSteps = max(1, $keepSteps);
        $kept = array_slice($steps, -$keepSteps);
        $first = reset($kept);
        $from = count($steps) > $keepSteps && $first !== false ? $first : $userIndex + 1;

        return self::at($messages, $userIndex, $from);
    }

    /**
     * Rebuild a cut on a history that grew since it was planned: a running
     * turn only appends, so the indexes still point at the same messages.
     *
     * @param  list<Message>  $messages
     */
    public static function at(array $messages, int $userIndex, int $from): ?self
    {
        if (! isset($messages[$userIndex]) || $from <= $userIndex) {
            return null;
        }

        $removed = [...array_slice($messages, 0, $userIndex), ...array_slice($messages, $userIndex + 1, $from - $userIndex - 1)];
        if ($removed === []) {
            return null;
        }

        return new self(
            $removed,
            [$messages[$userIndex], ...array_slice($messages, $from)],
            $userIndex,
            $from,
        );
    }

    /**
     * Group stored turns and keep the last `$keepTurns` of them. A turn starts
     * at a user row. Returns the index of the first kept row, or null when
     * fewer than `$keepTurns + 1` turns exist.
     *
     * @param  list<string>  $roles  the stored rows' roles, oldest first
     */
    public static function storedTurns(array $roles, int $keepTurns): ?int
    {
        $starts = [];
        foreach ($roles as $index => $role) {
            if ($role === MessageRole::User->value) {
                $starts[] = $index;
            }
        }

        $keepTurns = max(1, $keepTurns);
        if (count($starts) <= $keepTurns) {
            return null;
        }
        $kept = array_slice($starts, -$keepTurns);
        $first = reset($kept);

        return $first === false ? null : $first;
    }
}
