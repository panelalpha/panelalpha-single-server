<?php

namespace PanelAlpha\ClientArea\Http\Controllers\UserApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Route;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\UserApiToken;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\PanelToolRunner;
use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpTool;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use PanelAlpha\ClientArea\UserApi\Tools\ProjectToolRoutes;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;

/**
 * A server tool's own Client Area route ({@see ProjectToolRoutes},
 * {@see AccountEngineTool}): the tool with its arguments from the path, the
 * query string and the JSON body (the path wins), for the signed-in user. A
 * key limited to some projects reaches no server tool, as over MCP
 * ({@see PanelToolRunner}). The answer is the tool's, its refusal `{message}`
 * with its status.
 */
final class ServerToolController extends Controller
{
    public function __invoke(Request $request, Route $route): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof PanelUser, 401);
        /** @var class-string<McpTool> $class */
        $class = Payload::string($route->defaults[ProjectToolRoutes::TOOL] ?? null);

        $call = ApiKeyGate::callOf($request);
        $token = $call === null ? null : UserApiToken::query()->whereKey($call->key->getKey())->first();
        if ($token?->projects !== null) {
            return response()->json(['message' => sprintf(UserApiAccess::PROJECT_LIMITED, Payload::string($class::NAME))], 403);
        }

        $body = ProjectToolRoutes::body($request);
        // The path's placeholders only: the route's defaults (the tool, its activity) are no argument.
        $parameters = array_intersect_key(Payload::object($route->parameters()), array_flip(Payload::strings($route->parameterNames())));
        /** @var array<string, mixed> $arguments */
        $arguments = [...Payload::object($request->query->all()), ...$body, ...$parameters];

        $request->attributes->set('activity', ['tool' => Payload::string($class::NAME)]);

        try {
            $answer = app($class)->answer(new McpToolCall($user, $token, $arguments, null));
        } catch (UserApiRefusal $refusal) {
            return response()->json(['message' => $refusal->getMessage()], $refusal->status);
        }

        return response()->json($answer->data, $answer->status);
    }
}
