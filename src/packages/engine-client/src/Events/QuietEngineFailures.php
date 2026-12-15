<?php

namespace PanelAlpha\EngineClient\Events;

/**
 * A scope whose failed Engine calls the caller reports itself: every
 * {@see EngineCallFailed} dispatched inside it carries `callerReports`, so a
 * listener that tells people about a failure (the paid edition's
 * "Hosting Account Connection Error") stays quiet, while one that only keeps
 * a record (the incident log) still sees it. Nested scopes count.
 */
final class QuietEngineFailures
{
    private static int $depth = 0;

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    public static function run(callable $call): mixed
    {
        self::$depth++;

        try {
            return $call();
        } finally {
            self::$depth--;
        }
    }

    public static function active(): bool
    {
        return self::$depth > 0;
    }
}
