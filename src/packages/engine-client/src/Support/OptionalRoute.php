<?php

namespace PanelAlpha\EngineClient\Support;

use Closure;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * A call to a route an older Engine does not have: nothing serves the path
 * (404), or a route for another verb matches it (405). Either answer is null;
 * every other failure is the caller's.
 */
final class OptionalRoute
{
    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T|null
     */
    public static function call(Closure $call): mixed
    {
        try {
            return $call();
        } catch (EngineRequestException $e) {
            if (in_array($e->engineStatus, [404, 405], true)) {
                return null;
            }

            throw $e;
        }
    }
}
