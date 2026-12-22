<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Http\Controllers\UserApi\ProjectToolController;
use PanelAlpha\ClientArea\Http\Controllers\UserApi\ServerToolController;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The Client Area routes of the project tools that are not a Client Area
 * route themselves (the Engine operations the panel runs with its own token,
 * {@see EngineTool}, and a project's tasks, {@see TaskTool}): each one a
 * route under `/api/projects/{application}/…` the Vue app, a REST key and
 * MCP all reach, run by {@see ProjectToolController} with the tool's own
 * code and checks. The Client Area mounts one for every such tool in the
 * catalogue, a package's too, once every provider has registered its tools
 * ({@see McpToolCatalogue::register()}).
 *
 * An Engine operation's path is its Engine path under the project, each
 * placeholder named after the argument it fills
 * (`/projects/{username}/wp/plugins/{plugin}` is
 * `/api/projects/{application}/wp/plugins/{plugin}`). A server's own
 * operation ({@see AccountEngineTool}) is its Engine path under `/api/server`
 * (`/firewall/rules/{id}` is `/api/server/firewall/rules/{id}`), run by
 * {@see ServerToolController}.
 */
final class ProjectToolRoutes
{
    /** The route name of a tool: this, then its name. */
    public const string NAME_PREFIX = 'client-area.projects.tools.';

    /** The route name of a server tool: this, then its name. */
    public const string SERVER_NAME_PREFIX = 'client-area.server.tools.';

    /** The activity a server tool's write logs. */
    public const string SERVER_ACTIVITY = 'user.server.tool';

    /** The route parameter that names the tool's project. */
    public const string PROJECT = 'application';

    /** The tool class a route runs, in its defaults. */
    public const string TOOL = 'tool';

    /**
     * The activity a write logs, one for every tool (the panel had no such
     * routes before); the tool's name is its payload.
     */
    public const string ACTIVITY = 'user.instance.tool';

    public const string JSON_ONLY = 'Send the arguments as a JSON body (Content-Type: application/json).';

    /**
     * @param  list<class-string<McpTool>>  $classes  every class with a route of its own is registered; the others are left out
     */
    public static function register(array $classes): void
    {
        foreach ($classes as $class) {
            $uri = self::uriOf($class);
            if ($uri === null) {
                continue;
            }
            if (is_subclass_of($class, AccountEngineTool::class)) {
                Route::match([Payload::string($class::METHOD)], $uri, ServerToolController::class)
                    ->defaults(self::TOOL, $class)
                    ->defaults('activity', self::SERVER_ACTIVITY)
                    ->name(self::SERVER_NAME_PREFIX.Payload::string($class::NAME));

                continue;
            }
            Route::match([Payload::string($class::METHOD)], $uri, ProjectToolController::class)
                ->defaults(self::TOOL, $class)
                ->defaults('activity', self::ACTIVITY)
                // A project is a panel id: `/projects/onboarding/…` is never one.
                ->where(self::PROJECT, '[0-9]+')
                ->name(self::NAME_PREFIX.Payload::string($class::NAME));
        }
    }

    /**
     * The activity a write of a tool with a route of its own logs; null for a
     * tool that runs a Client Area route, which logs its own.
     *
     * @param  class-string<McpTool>  $class
     */
    public static function activityOf(string $class): ?string
    {
        if (self::uriOf($class) === null) {
            return null;
        }

        return is_subclass_of($class, AccountEngineTool::class) ? self::SERVER_ACTIVITY : self::ACTIVITY;
    }

    /**
     * A tool route's JSON body as the client sent it, so a REST call passes
     * the arguments an MCP call passes: the global TrimStrings and
     * ConvertEmptyStringsToNull middleware would turn an empty `replacement`
     * of `wp_search_replace` into a missing one and trim a search's edge spaces.
     *
     * A body that is not JSON is refused rather than read as no arguments.
     *
     * @return array<string, mixed>
     *
     * @throws HttpResponseException 415 for a body that is not JSON
     */
    public static function body(Request $request): array
    {
        if ($request->isJson()) {
            return Payload::object(json_decode($request->getContent(), true));
        }
        if ($request->getContent() !== '') {
            throw new HttpResponseException(response()->json(['message' => self::JSON_ONLY], 415));
        }

        return [];
    }

    /**
     * The route URI of a tool that has a route of its own; null for one that
     * runs a Client Area route.
     *
     * @param  class-string<McpTool>  $class
     */
    public static function uriOf(string $class): ?string
    {
        if (is_subclass_of($class, AccountEngineTool::class)) {
            /** @var array<string, string> $arguments */
            $arguments = $class::PATH;

            return 'server'.(string) preg_replace_callback(
                '#\{(\w+)\}#',
                static fn (array $match): string => '{'.($arguments[$match[1]] ?? $match[1]).'}',
                Payload::string($class::ENGINE_PATH),
            );
        }
        if (is_subclass_of($class, EngineTool::class)) {
            /** @var array<string, string> $arguments */
            $arguments = $class::PATH;
            $path = (string) preg_replace_callback(
                '#\{(\w+)\}#',
                static fn (array $match): string => '{'.($match[1] === 'username' ? self::PROJECT : ($arguments[$match[1]] ?? $match[1])).'}',
                Payload::string($class::ENGINE_PATH),
            );

            return 'projects/{'.self::PROJECT.'}'.substr($path, strlen('/projects/{'.self::PROJECT.'}'));
        }
        if (is_subclass_of($class, TaskTool::class)) {
            return 'projects/{'.self::PROJECT.'}'.Payload::string($class::ROUTE_PATH);
        }

        return null;
    }

    /**
     * The route name of a tool that has a route of its own; null for one that
     * runs a Client Area route.
     *
     * @param  class-string<McpTool>  $class
     */
    public static function nameOf(string $class): ?string
    {
        if (self::uriOf($class) === null) {
            return null;
        }

        return (is_subclass_of($class, AccountEngineTool::class) ? self::SERVER_NAME_PREFIX : self::NAME_PREFIX).Payload::string($class::NAME);
    }
}
