<?php

namespace PanelAlpha\AiConsole\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\AiConsole\Support\ConsoleSwitch;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every `/api/ai-console` route answers a signed-in user 404 while the release
 * does not offer the console. The routes stay registered, so the MCP tool
 * catalogue and the route cache are the same either way.
 */
final class EnsureConsoleAvailable
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(ConsoleSwitch::available(), 404);

        return $next($request);
    }
}
