<?php

namespace PanelAlpha\EngineClient;

/**
 * A scope that does not wait on an Engine known to be down: a call to one whose
 * breaker is open ({@see EngineHealth}) fails unsent, and any other waits only
 * {@see EngineClient::MCP_CONNECT_TIMEOUT_SECONDS} for a connection. For callers
 * that share a few workers, where calls to one dead Engine would hold up those
 * to the others. The scheduled load check closes the breaker again.
 */
final class DownEngines
{
    private static int $depth = 0;

    /**
     * @template T
     *
     * @param  callable(): T  $calls
     * @return T
     */
    public static function failFast(callable $calls): mixed
    {
        self::$depth++;

        try {
            return $calls();
        } finally {
            self::$depth--;
        }
    }

    public static function failFastActive(): bool
    {
        return self::$depth > 0;
    }
}
