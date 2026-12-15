<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\ApiActivity\McpActivity;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\Mcp\McpTokenService;
use PanelAlpha\ClientArea\Http\Requests\Mcp\McpActivityRequest;
use PanelAlpha\ClientArea\Http\Requests\Mcp\McpTokenCommandsRequest;
use PanelAlpha\ClientArea\Http\Requests\Mcp\McpTokenProjectsRequest;
use PanelAlpha\ClientArea\Http\Requests\Mcp\McpTokenRequest;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * Connect AI: the user's MCP tokens, and the panel's log of their calls.
 * A new token is an MCP key of the user (`<panel>/mcp`, the panel's tools);
 * the Engine MCP tokens made before stay listed and keep working until the
 * user deletes them. Each user sees, revokes and deletes only their own
 * (`McpTokenService`). As in the old panel, the routes need only `auth`;
 * the reach lives in `McpProjectScope`.
 *
 * Token responses keep the Engine's shape the CA reads: `{data:[…]}` /
 * `{data:{…}}`; an Engine token is listed with its Engine (`engine_id`),
 * which revoke, delete and the tool limit take with the token's id
 * (`?engine_id=`); a key is listed without one and named by its id alone.
 * `/mcp-tokens/activity` is the panel's own log of tool calls
 * ({@see McpActivity}), `{data, meta}`.
 */
final class McpController extends Controller
{
    use ResolvesAuthenticatedUser;

    public function __construct(
        private readonly McpTokenService $tokens,
        private readonly McpActivity $activity,
    ) {}

    public function tokens(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->tokens->tokensOf($this->panelUser($request))]);
    }

    public function store(McpTokenRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tokens->mint($this->panelUser($request), $request->tokenName(), $request->projects(), $request->commands(), $request->expiresIn())], 201);
    }

    public function updateCommands(McpTokenCommandsRequest $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->updateCommands($this->panelUser($request), $id, $request->commands(), self::engineId($request))]);
    }

    public function updateProjects(McpTokenProjectsRequest $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->updateProjects($this->panelUser($request), $id, $request->projects(), self::engineId($request))]);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->revoke($this->panelUser($request), $id, self::engineId($request))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->delete($this->panelUser($request), $id, self::engineId($request))]);
    }

    public function activity(McpActivityRequest $request): JsonResponse
    {
        return response()->json($this->activity->page($this->panelUser($request), $request->tokenIds(), $request->tokenType(), $request->page(), $request->engineId()));
    }

    /**
     * The token's Engine (`engine_id`, as the list names it), when the
     * request names it: `{id}` is the token's id on that Engine.
     *
     * @throws ValidationException
     */
    private static function engineId(Request $request): ?int
    {
        $params = $request->validate(['engine_id' => ['sometimes', 'nullable', 'integer', 'min:1']]);

        return Payload::int($params['engine_id'] ?? null);
    }
}
