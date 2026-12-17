<?php

namespace PanelAlpha\ClientArea\Http\Controllers\UserApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Route;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Http\Middleware\EnsureEnvFileConfirmed;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\ApiPrivilegeMap;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * A project tool's own Client Area route ({@see ProjectToolRoutes}): the
 * signed-in user's project (the route binding already checked it is theirs),
 * the user's privileges on it allowing the tool's area and access
 * ({@see ApiPrivilegeMap}), a browser's recent confirmation for a tool that
 * changes env values, then the tool with its arguments from the path,
 * the query string and the JSON body (the path wins). The answer is the
 * tool's, its refusal `{message}` with its status.
 */
final class ProjectToolController extends Controller
{
    public function __invoke(Request $request, Route $route, Application $application, AccessResolver $access, UserApiAccess $keys): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof PanelUser, 401);
        /** @var class-string<McpTool> $class */
        $class = Payload::string($route->defaults[ProjectToolRoutes::TOOL] ?? null);

        $area = $class::area();
        if (! ApiPrivilegeMap::allows($area, Payload::string($class::ACCESS), $access->privileges($user, $application), $keys->owns($user, $application))) {
            return response()->json(['message' => 'Your access to this project does not allow '.Payload::string($class::NAME).'.'], 403);
        }
        // After the privilege check: a user who may not change env values is refused, not asked for a password.
        if ($class::CHANGES_ENV_VALUES) {
            $confirm = app(EnsureEnvFileConfirmed::class)->refusal($request);
            if ($confirm !== null) {
                return $confirm;
            }
        }

        // The path's placeholders only: the route's defaults (the tool, its activity) are no argument.
        $parameters = array_intersect_key(Payload::object($route->parameters()), array_flip(Payload::strings($route->parameterNames())));
        unset($parameters[ProjectToolRoutes::PROJECT]);
        $body = ProjectToolRoutes::body($request);
        /** @var array<string, mixed> $arguments */
        $arguments = [...Payload::object($request->query->all()), ...$body, ...$parameters, 'name' => (string) $application->engine_username];

        $request->attributes->set('activity', ['tool' => Payload::string($class::NAME)]);
        $call = ApiKeyGate::callOf($request);
        $token = $call === null ? null : UserApiToken::query()->whereKey($call->key->getKey())->first();

        try {
            $answer = app($class)->answer(new McpToolCall($user, $token, $arguments, $application));
        } catch (UserApiRefusal $refusal) {
            return response()->json(['message' => $refusal->getMessage()], $refusal->status);
        }

        return response()->json($answer->data, $answer->status);
    }
}
