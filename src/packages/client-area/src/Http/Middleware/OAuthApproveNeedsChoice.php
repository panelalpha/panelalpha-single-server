<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthTokens;
use PanelAlpha\ClientArea\McpOAuth\PendingAuthorization;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use Symfony\Component\HttpFoundation\Response;

/**
 * On Passport's approve (`POST /oauth/authorize`): the consent page decides
 * what the client's key may do, so an approve is refused (403) unless the
 * user saved a choice of projects and tools for that client first
 * (`POST /api/community/mcp-oauth/authorization`), or approved it before;
 * and no code is issued while MCP is off for the panel or the user. Otherwise
 * a client calling approve by itself with the user's cookie would get a key for
 * every project and every tool.
 */
final class OAuthApproveNeedsChoice
{
    public const string NO_CHOICE = 'Choose what the AI tool may reach on the consent page before you approve it.';

    public function __construct(
        private readonly McpAvailability $availability,
        private readonly UserApiPolicy $policy,
        private readonly McpOAuthTokens $connections,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $pending = PendingAuthorization::of($request);
        if (! $user instanceof PanelUser || $pending === null) {
            // Passport answers a guest or a missing request itself.
            return $next($request);
        }

        if (! $this->availability->enabled()) {
            return response()->json(['message' => McpTurnedOff::MESSAGE], 403);
        }
        if (! $this->policy->enabled($user, UserApiKind::MCP)) {
            return response()->json(['message' => McpTurnedOff::USER_MESSAGE], 403);
        }

        // The code is issued to the user the request was made for.
        $userId = Payload::int($pending[2]->getUser()?->getIdentifier()) ?? Payload::int($user->getAuthIdentifier()) ?? 0;
        $grant = $this->connections->grantOf($pending[2]->getClient()->getIdentifier(), $userId);
        if ($grant === null) {
            return response()->json(['message' => self::NO_CHOICE], 403);
        }

        return $next($request);
    }
}
