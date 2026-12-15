<?php

namespace PanelAlpha\ClientArea\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Http\Concerns\ResolvesAuthenticatedUser;
use PanelAlpha\ClientArea\UserApi\ApiAccessAnswer;

/**
 * `GET /api/connect-ai/api-access` on a panel with several users: the answer
 * Connect AI's token dialog reads its commands from, for whom `/home` lets
 * choose them (`connect-ai.commands`). The Community panel serves the same
 * address from its own package, with the owner's switches.
 */
final class ApiAccessController extends Controller
{
    use ResolvesAuthenticatedUser;

    public function show(Request $request, ApiAccessAnswer $answer): JsonResponse
    {
        return response()->json($answer->payload($this->panelUser($request)));
    }
}
