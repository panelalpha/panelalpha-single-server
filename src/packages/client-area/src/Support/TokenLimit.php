<?php

namespace PanelAlpha\ClientArea\Support;

/**
 * A token's MCP command or REST operation list held to a limit. Null on either
 * side means every one: a null limit keeps the request as it is, a null
 * request becomes the limit. The request's order is kept.
 */
final class TokenLimit
{
    /**
     * @param  list<string>|null  $requested
     * @param  list<string>|null  $limit
     * @return list<string>|null
     */
    public static function clamp(?array $requested, ?array $limit): ?array
    {
        if ($limit === null) {
            return $requested === null ? null : array_values(array_unique($requested));
        }

        if ($requested === null) {
            return array_values(array_unique($limit));
        }

        return array_values(array_unique(array_intersect($requested, $limit)));
    }

    /**
     * Whether two lists name the same entries, whatever the order.
     *
     * @param  list<string>|null  $a
     * @param  list<string>|null  $b
     */
    public static function same(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        $a = array_values(array_unique($a));
        $b = array_values(array_unique($b));
        sort($a, SORT_STRING);
        sort($b, SORT_STRING);

        return $a === $b;
    }
}
