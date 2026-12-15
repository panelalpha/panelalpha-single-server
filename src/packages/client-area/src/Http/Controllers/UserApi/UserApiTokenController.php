<?php

namespace PanelAlpha\ClientArea\Http\Controllers\UserApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiKindRequest;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenPermissionsRequest;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenProjectsRequest;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenStoreRequest;
use PanelAlpha\ClientArea\UserApi\UserApiAccess;
use PanelAlpha\ClientArea\UserApi\UserApiActivity;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;

/**
 * The signed-in user's own API tokens (`/api/user-api/*`, paid editions):
 * whether each kind is on for the user, the tokens, what a token can be
 * limited to, and what the tokens did.
 */
final class UserApiTokenController extends Controller
{
    public function __construct(
        private readonly UserApiTokens $tokens,
        private readonly UserApiAccess $access,
        private readonly UserApiCatalogue $catalogue,
        private readonly UserApiActivity $activity,
    ) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->access->status(self::user($request))]);
    }

    public function index(UserApiKindRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tokens->of(self::user($request), $request->kind())]);
    }

    public function store(UserApiTokenStoreRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->tokens->create(
            self::user($request),
            $request->kind(),
            $request->tokenName(),
            $request->permissions(),
            $request->expiresIn(),
            $request->projects(),
        )], 201);
    }

    public function updatePermissions(UserApiTokenPermissionsRequest $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->updatePermissions(self::user($request), $id, $request->permissions())]);
    }

    public function updateProjects(UserApiTokenProjectsRequest $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->updateProjects(self::user($request), $id, $request->projects())]);
    }

    /**
     * The projects a token may be limited to, the same choice for both kinds:
     * each project's Engine username (what a token's `projects` names), name
     * and domain.
     */
    public function projects(Request $request, McpProjectScope $scope): JsonResponse
    {
        return response()->json(['data' => $scope->everyChoice(self::user($request))]);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->revoke(self::user($request), $id)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->tokens->delete(self::user($request), $id)]);
    }

    public function activity(UserApiKindRequest $request): JsonResponse
    {
        return response()->json($this->activity->page(self::user($request), $request->kind(), $request->tokenIds(), $request->page(), $request->perPage()));
    }

    public function catalogue(UserApiKindRequest $request): JsonResponse
    {
        return response()->json(['data' => $request->kindOrRest() === UserApiKind::MCP
            ? $this->catalogue->mcp($request->user())
            : $this->catalogue->rest($request->user())]);
    }

    private static function user(Request $request): PanelUser
    {
        $user = $request->user();
        abort_unless($user instanceof PanelUser, 401);

        return $user;
    }
}
