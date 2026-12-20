<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthTokens;
use PanelAlpha\ClientArea\McpOAuth\PendingAuthorization;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * On Passport's deny (`DELETE /oauth/authorize`): the choice the user saved
 * on the consent page for the denied request is forgotten, so the next
 * request of the client needs a fresh one before it is approved
 * ({@see OAuthApproveNeedsChoice}).
 */
final class OAuthDenyForgetsChoice
{
    public function __construct(private readonly McpOAuthTokens $connections) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $pending = PendingAuthorization::of($request);
        if ($user instanceof PanelUser && $pending !== null && hash_equals($pending[1], Payload::string($request->input('auth_token')))) {
            $userId = Payload::int($pending[2]->getUser()?->getIdentifier()) ?? Payload::int($user->getAuthIdentifier()) ?? 0;
            $this->connections->forgetUnusedChoice($pending[2]->getClient()->getIdentifier(), $userId);
        }

        return $next($request);
    }
}
