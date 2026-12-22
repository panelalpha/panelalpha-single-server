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
use PanelAlpha\ClientArea\McpOAuth\PendingChoice;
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
 *
 * The saved choice takes the place of the client's earlier connection once
 * Passport has issued the code, so an approval that fails ends nothing.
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

        [$session, $authToken, $authRequest] = $pending;
        $clientId = $authRequest->getClient()->getIdentifier();
        $userId = Payload::int($user->getAuthIdentifier()) ?? 0;
        $choice = PendingChoice::for($session, $authToken);
        if ($choice === null && $this->connections->grantOf($clientId, $userId) === null) {
            return response()->json(['message' => self::NO_CHOICE], 403);
        }

        $response = $next($request);
        if ($choice !== null && self::issuedCode($response)) {
            PendingChoice::forget($session);
            $this->connections->choose($clientId, $userId, $choice->projects, $choice->commands, $choice->access, $choice->areas);
        }

        return $response;
    }

    /** Whether Passport approved the request: it sends the client back with a code, a refusal with an `error`. */
    private static function issuedCode(Response $response): bool
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $response->isRedirection() && isset($query['code']);
    }
}
