<?php

namespace PanelAlpha\ClientArea\Http\Controllers\McpOAuth;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Http\Requests\KnownFields;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthTokens;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthPermissions;
use PanelAlpha\ClientArea\McpOAuth\PendingAuthorization;
use PanelAlpha\ClientArea\McpOAuth\PendingChoice;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\TokenLimit;
use PanelAlpha\ClientArea\UserApi\UserApiCatalogue;
use PanelAlpha\ClientArea\UserApi\UserApiKind;

/**
 * The consent page's API (`/api/community/mcp-oauth/authorization`, the path
 * the one Client Area SPA calls in every edition).
 *
 * `GET` answers the MCP client's request Passport's `GET /oauth/authorize` put
 * in the signed-in user's session, with what the page needs to answer it
 * through Passport's own `POST` (approve) or `DELETE` (deny) `/oauth/authorize`:
 * Passport's `auth_token` and the session's CSRF token, for a form the browser
 * submits itself. It also offers what the client's key may be given: the
 * user's projects ({@see McpProjectScope}), an access level, the areas and the
 * tools (`commands`, {@see UserApiCatalogue::mcp()}). Outside the Community
 * panel the tools are named one by one, so a tool added later is not reached
 * without a new approval.
 *
 * `POST` keeps the user's choice for that request before the page approves
 * it ({@see PendingChoice}); the approval makes it the connection's, and the
 * client's first call makes its user MCP key with it ({@see McpOAuthTokens}).
 *
 * While MCP is turned off, or the edition's {@see UserApiPolicy} keeps the
 * user off it, the page is told so (`mcp_enabled` false, no tools offered and
 * no Engine call) and `POST` is a 403.
 */
final class OAuthConsentController extends Controller
{
    private const NO_REQUEST = 'There is no connection request to answer. Start the connection again from your AI tool.';

    public function __construct(
        private readonly UserApiCatalogue $catalogue,
        private readonly McpProjectScope $scope,
        private readonly McpOAuthTokens $connections,
        private readonly McpAvailability $availability,
        private readonly UserApiPolicy $policy,
        private readonly CommunityPanel $community,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $pending = $this->pending($request);
        $user = $request->user();
        if ($pending === null || ! $user instanceof PanelUser) {
            return response()->json(['message' => self::NO_REQUEST], 404);
        }
        [$session, $authToken, $authRequest] = $pending;
        $enabled = $this->availability->enabled() && $this->policy->enabled($user, UserApiKind::MCP);

        $permissions = $enabled ? $this->permissions($user) : null;

        $redirectUri = (string) ($authRequest->getRedirectUri() ?? '');
        $parts = parse_url($redirectUri);
        $areas = $permissions?->areas();
        $grant = $this->connections->grantOf($authRequest->getClient()->getIdentifier(), Payload::int($user->getAuthIdentifier()) ?? 0);

        return response()->json(['data' => [
            'mcp_enabled' => $enabled,
            'client_name' => $authRequest->getClient()->getName(),
            'redirect_uri' => $redirectUri,
            'redirect_host' => is_array($parts) ? ($parts['host'] ?? ($parts['scheme'] ?? '')) : '',
            'scopes' => array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $authRequest->getScopes()),
            'auth_token' => $authToken,
            'csrf_token' => $session->token(),
            'projects' => $this->scope->everyChoice($user),
            'permissions' => $areas === null ? null : [
                'access' => McpOAuthPermissions::ACCESS,
                'areas' => $areas,
            ],
            'commands' => $permissions?->offered(),
            // What the user allowed this client last time, else everything.
            'chosen' => [
                'projects' => $grant?->projects,
                'access' => $grant !== null && $areas !== null ? $grant->access : McpOAuthPermissions::FULL,
                'areas' => $areas === null ? null : ($grant !== null && $grant->areas !== null ? $grant->areas : array_column($areas, 'key')),
                'commands' => $areas === null ? null : $grant?->commands,
            ],
        ]]);
    }

    public function store(Request $request): JsonResponse|Response
    {
        if (! $this->availability->enabled()) {
            return response()->json(['message' => McpTurnedOff::MESSAGE], 403);
        }

        $pending = $this->pending($request);
        $user = $request->user();
        if ($pending === null || ! $user instanceof PanelUser
            || ! hash_equals($pending[1], Payload::string($request->input('auth_token')))) {
            return response()->json(['message' => self::NO_REQUEST], 404);
        }
        if (! $this->policy->enabled($user, UserApiKind::MCP)) {
            return response()->json(['message' => McpTurnedOff::USER_MESSAGE], 403);
        }

        $permissions = $this->permissions($user);

        $areas = array_column($permissions->areas(), 'key');
        $projects = array_column($this->scope->everyChoice($user), 'username');
        $offered = array_column($permissions->offered(), 'name');
        // Each item once, each one offered: a longer list is refused before
        // its items are checked ({@see KnownFields::capLists()}).
        $rules = [
            'projects' => ['present', 'nullable', 'array', 'min:1', 'max:'.max(1, count($projects))],
            'projects.*' => ['string', 'distinct', Rule::in($projects)],
            'access' => ['required', 'string', Rule::in(McpOAuthPermissions::ACCESS)],
            'areas' => ['required', 'array', 'min:1', 'max:'.max(1, count($areas))],
            'areas.*' => ['string', 'distinct', Rule::in($areas)],
            'commands' => ['sometimes', 'nullable', 'array', 'min:1', 'max:'.max(1, count($offered))],
            'commands.*' => ['string', 'distinct', Rule::in($offered)],
        ];
        KnownFields::capLists($request->all(), $rules);
        $choice = $request->validate($rules);

        $access = Payload::string($choice['access']);
        $picked = Payload::strings($choice['areas'] ?? []);
        $commands = $permissions->commandsFor($access, $picked, openEnded: $this->community->active());
        $single = $choice['commands'] ?? null;
        if (is_array($single)) {
            $commands = TokenLimit::clamp(Payload::strings($single), $commands) ?? [];
            sort($commands, SORT_STRING);
        }
        if ($commands === []) {
            return response()->json([
                'message' => 'This choice leaves the AI tool nothing it may do. Pick more areas or wider access.',
                'errors' => ['areas' => ['This choice leaves the AI tool nothing it may do.']],
            ], 422);
        }

        $projects = $choice['projects'] === null ? null : Payload::strings($choice['projects']);
        sort($picked, SORT_STRING);

        (new PendingChoice($projects, $commands, $access, $picked))->keep($pending[0], $pending[1]);

        return response()->noContent();
    }

    /**
     * @return array{Session, string, AuthorizationRequestInterface}|null
     */
    private function pending(Request $request): ?array
    {
        return PendingAuthorization::of($request);
    }

    /**
     * The tool choice: every tool a user MCP key of the user reaches, so no
     * Reseller Area tool for a user who is no reseller.
     */
    private function permissions(PanelUser $user): McpOAuthPermissions
    {
        return new McpOAuthPermissions($this->catalogue->mcp($user));
    }
}
