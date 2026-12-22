<?php

namespace PanelAlpha\ClientArea\UserApi;

use Illuminate\Http\Request;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The project limit of the key a Client Area route runs for: a REST key's
 * abilities, or the MCP key whose tool replays the route
 * ({@see ClientAreaRouteCall::projectsOf()}). The key gate checks the project
 * the route names; a route that also acts on another project (the other side
 * of a staging pair) checks that one here.
 */
final class KeyProjectLimit
{
    /** As the key gate words it. */
    public const string OUT_OF_REACH = 'This key may not reach that project.';

    /** `%s` the operation a key limited to some projects may not call. */
    public const string LIMITED = 'This key is limited to some projects, so it may not call %s.';

    /**
     * The Engine usernames the call's key is limited to; null for a browser's
     * call or a key that reaches every project.
     *
     * @return list<string>|null
     */
    public static function of(Request $request): ?array
    {
        return ApiKeyGate::callOf($request)?->abilities->projects() ?? ClientAreaRouteCall::projectsOf($request);
    }

    /**
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException 403 when the call's key is limited to other projects
     */
    public static function assertReaches(Request $request, ?Application $application): void
    {
        $limit = self::of($request);
        if ($application !== null && $limit !== null && ! in_array((string) $application->engine_username, $limit, true)) {
            abort(403, self::OUT_OF_REACH);
        }
    }

    /**
     * For a route that makes a new project from the one it names: the key
     * could make projects it cannot reach, see or delete afterwards.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException 403 when the call's key is limited to some projects
     */
    public static function assertMayCreateProjects(Request $request, string $operation): void
    {
        if (self::of($request) !== null) {
            abort(403, sprintf(self::LIMITED, $operation));
        }
    }
}
