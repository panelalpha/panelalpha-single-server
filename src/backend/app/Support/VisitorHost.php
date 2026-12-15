<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The `host[:port]` the visitor's browser used, as its `Origin` names it.
 *
 * The container nginx forwards the Host without the port, so the port comes
 * from `X-Forwarded-Port`, which that nginx always sets itself (to the port the
 * trusted Engine front reported, else nothing): a visitor's own header never
 * reaches the app. Used for the own-origin checks only.
 *
 * @see src/config/nginx.conf (`$panelalpha_front_port`)
 */
final class VisitorHost
{
    public static function of(Request $request): string
    {
        $port = self::forwardedPort($request);

        // 80 and 443 are no part of an origin (the own-origin checks drop them).
        if ($port === null || $port === 80 || $port === 443) {
            return strtolower($request->getHttpHost());
        }

        return strtolower($request->getHost()).':'.$port;
    }

    private static function forwardedPort(Request $request): ?int
    {
        $port = $request->headers->get('X-Forwarded-Port');
        if ($port === null || preg_match('/^\d{1,5}$/', $port) !== 1) {
            return null;
        }

        $port = (int) $port;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }
}
