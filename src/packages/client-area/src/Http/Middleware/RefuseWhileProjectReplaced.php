<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectReplaceMark;
use PanelAlpha\ClientArea\Support\EngineText;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the file-manager writes and the WordPress tool changes: while a backup
 * restore or a staging push replaces the project ({@see ProjectReplaceMark}),
 * the write answers the busy 409 the Engine gives the backup and staging
 * calls, instead of a 200 whose change the restore or the push then removes.
 *
 * The route's `{application}` is already resolved for the user (a foreign id
 * is the route's 404), so the 409 never tells about another user's project.
 */
final class RefuseWhileProjectReplaced
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $application = $request->route('application');
        if ($application instanceof Application && ProjectReplaceMark::running($application->id)) {
            return response()->json(['message' => EngineText::SAFE_REFUSAL], 409);
        }

        return $next($request);
    }
}
