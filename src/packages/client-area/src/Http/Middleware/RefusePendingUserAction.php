<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\UserActionGate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `user-action` (old `enforce_user_action`,
 * EnforceUserActionMiddleware): a signed-in user who must
 * change their password or set up the admin-forced 2FA gets 403 with the
 * {@see UserActionGate}'s message on every route that carries it, except the
 * routes that let them do it. Reads are held too, as in the old panel.
 */
final class RefusePendingUserAction
{
    public function __construct(private readonly UserActionGate $gate) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $refusal = $user === null ? null : $this->gate->refusal($user, $request);
        if ($refusal !== null) {
            abort(403, $refusal);
        }

        return $next($request);
    }
}
