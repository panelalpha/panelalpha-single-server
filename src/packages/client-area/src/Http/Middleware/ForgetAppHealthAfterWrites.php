<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use PanelAlpha\ClientArea\Http\Controllers\Project\AppHealthController;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\Keys\ClientAreaApiRoutes;
use Symfony\Component\HttpFoundation\Response;

/**
 * A write to a project (env vars applied, start/stop/restart, a workload or
 * setting change) can change what the app health probe finds, while
 * {@see AppHealthController} reuses its answer for a minute. The cached
 * answer of every project the route names is dropped once the write was
 * accepted.
 */
final class ForgetAppHealthAfterWrites
{
    private const array READS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $route = $request->route();
        if (in_array($request->getMethod(), self::READS, true) || ! $route instanceof Route || $response->getStatusCode() >= 400) {
            return $response;
        }

        foreach (ClientAreaApiRoutes::PROJECT_PARAMETERS as $parameter) {
            if (! $route->hasParameter($parameter)) {
                continue;
            }
            $value = $route->parameter($parameter);
            $id = $value instanceof Application ? $value->id : Payload::int($value);
            if ($id !== null) {
                Cache::forget(AppHealthController::cacheKey($id));
            }
        }

        return $response;
    }
}
