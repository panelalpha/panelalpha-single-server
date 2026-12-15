<?php

namespace PanelAlpha\Community\Http\Controllers;

use Illuminate\Routing\Controller;
use PanelAlpha\ClientArea\Access\ClientLimit;
use PanelAlpha\ClientArea\Access\ClientLimitReached;

/**
 * `POST /register`, `/verify-code` and `/resend-code` on a panel without the
 * paid sign-up. Community has one user, made by the first-run setup, so a
 * sign-up is refused with the same 409 and `error_type` as on a paid panel
 * whose plan keeps one client, instead of a 404 that reads like a missing
 * page.
 */
final class NoSignUpController extends Controller
{
    /**
     * @throws ClientLimitReached unless the plan allows many clients
     */
    public function __invoke(ClientLimit $limit): never
    {
        $limit->ensureSignUp();

        // No package here can create an account by sign-up.
        abort(404);
    }
}
