<?php

namespace App\Support;

use Illuminate\Routing\Events\RouteMatched;

/**
 * A numeric route parameter (`whereNumber()`) too large for an integer is an
 * id no row can have: 404, as any other unknown id, instead of a `TypeError`
 * in a controller typed `int $id`.
 */
final class OversizedRouteIds
{
    /** The patterns `whereNumber()` (and a hand-written `\d+`) put on a parameter. */
    private const array NUMERIC = ['[0-9]+', '\d+'];

    public static function handle(RouteMatched $event): void
    {
        foreach ($event->route->wheres as $name => $pattern) {
            if (! in_array($pattern, self::NUMERIC, true)) {
                continue;
            }
            $value = $event->route->parameter((string) $name);
            if (is_string($value) && ! self::fitsAnInteger($value)) {
                abort(404);
            }
        }
    }

    public static function fitsAnInteger(string $digits): bool
    {
        $digits = ltrim($digits, '0');
        $max = (string) PHP_INT_MAX;

        return strlen($digits) < strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) <= 0);
    }
}
