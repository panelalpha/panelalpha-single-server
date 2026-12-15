<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\UserApi\ApiAccessAnswer;
use Illuminate\Routing\Controller;
use PanelAlpha\Community\ApiAccess\ApiAccessSettings;
use PanelAlpha\Community\Http\Requests\ApiAccessRequest;

/**
 * API access (`/api/community/api-access`): whether the REST API and MCP are
 * on, and what a key can be limited to. The Community owner reads and saves
 * the panel's switches; on a panel with several users the read answers for
 * the user (Connect AI's command choice, `connect-ai.commands`).
 */
final class ApiAccessController extends Controller
{
    public function __construct(private readonly ApiAccessSettings $settings) {}

    public function show(Request $request, Container $container, ApiAccessAnswer $answer): JsonResponse
    {
        $user = self::owner($request);

        return response()->json(SingleUserMode::active($container)
            ? $this->settings->payload($user)
            : $answer->payload($user));
    }

    public function update(ApiAccessRequest $request): JsonResponse
    {
        return response()->json($this->settings->save(self::owner($request), $request->changes()));
    }

    private static function owner(Request $request): PanelUser
    {
        $user = $request->user();
        abort_unless($user instanceof PanelUser, 401);

        return $user;
    }
}
