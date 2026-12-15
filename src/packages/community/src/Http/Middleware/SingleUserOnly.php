<?php

namespace PanelAlpha\Community\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Access\FreeEditionAccounts;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Community route answers 404 outside single-user mode, before any input is
 * validated. Per request, not at route registration: the edition can change.
 *
 * These are the owner's settings, so an account a paid edition left behind
 * ({@see FreeEditionAccounts}) gets its 403 here, as on the `user-action`
 * routes.
 */
final class SingleUserOnly
{
    public function __construct(
        private readonly Container $container,
        private readonly FreeEditionAccounts $accounts,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(SingleUserMode::active($this->container), 404);
        $user = $request->user();
        $inactive = $user === null ? null : $this->accounts->refusal($user->getAuthIdentifier());
        if ($inactive !== null) {
            abort(403, $inactive);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
