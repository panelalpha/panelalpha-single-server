<?php

namespace PanelAlpha\ApiKeys;

use Illuminate\Routing\Route;

/**
 * The operation a route is, as a key's `api:` abilities name it: the method
 * and the route's URI without the API's prefix (`api-keys.route_prefix`), so
 * `GET /api/projects/{username}` is `GET /projects/{username}` whatever
 * project the call names. `HEAD` is the `GET` it answers like.
 */
final class Operation
{
    public static function of(Route $route, string $method): string
    {
        $method = strtoupper($method) === 'HEAD' ? 'GET' : strtoupper($method);

        return $method.' '.self::path($route->uri());
    }

    /**
     * A route URI as an operation's path: the prefix left out, one leading
     * slash, an optional placeholder's `?` dropped.
     */
    public static function path(string $uri): string
    {
        $prefix = trim(config()->string('api-keys.route_prefix', 'api'), '/');
        $uri = trim($uri, '/');
        if ($prefix !== '' && ($uri === $prefix || str_starts_with($uri, $prefix.'/'))) {
            $uri = substr($uri, strlen($prefix));
        }

        return '/'.trim(str_replace('?}', '}', $uri), '/');
    }
}
