<?php

namespace App\Http\Controllers;

use App\Services\Auth\LoginService;
use App\Support\HomePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Access\FreeEditionAccounts;

class HomeController extends Controller
{
    public function __construct(
        private readonly HomePayload $home,
        private readonly FreeEditionAccounts $accounts,
        private readonly LoginService $login,
    ) {}

    /**
     * Guest-compatible /api/home for Client Area boot; includes user when authenticated.
     *
     * The session of an account that is inactive while the panel runs the
     * free edition ends here, so the Client Area boots to its sign-in page
     * instead of a dashboard whose every call is refused.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user !== null && $request->hasSession() && $this->accounts->refusal($user->getAuthIdentifier()) !== null) {
            $this->login->logout($request);
        }

        return response()->json($this->home->build());
    }
}
