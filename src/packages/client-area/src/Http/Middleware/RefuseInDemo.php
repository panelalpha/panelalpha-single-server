<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Support\DemoModeRefusal;
use Symfony\Component\HttpFoundation\Response;

/**
 * `refuse-in-demo`: a route a demo panel answers with its 403 before anything
 * else runs ({@see DemoMode}): a one-click login to a tool, a revealed
 * credential, a new project, or a write to an outside system other than the
 * Engine. A route that only changes an Engine needs no alias: the Engine
 * client refuses it.
 */
final class RefuseInDemo
{
    public const string ALIAS = 'refuse-in-demo';

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws DemoModeRefusal
     */
    public function handle(Request $request, Closure $next): Response
    {
        DemoMode::refuse();

        return $next($request);
    }
}
