<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use PanelAlpha\ClientArea\Contracts\McpAvailability;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Mcp\McpGate;
use PanelAlpha\ClientArea\Mcp\McpTurnedOff;
use PanelAlpha\ClientArea\McpOAuth\McpOAuthTokens;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\McpRouter;
use PanelAlpha\ClientArea\UserApi\UserApiFirewall;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * OAuth on the Client Area's `/mcp` and `/mcp/check`, in every edition. A
 * global middleware, so it runs before the route's `throttle:mcp` and the
 * `McpGate`:
 *
 * - a bearer that is neither a Connect AI token (`<id>|<secret>`) nor a user
 *   MCP key (`pa_<id>_<secret>`, which the {@see UserApiTokens} check
 *   further on) is a Passport access token: Passport's resource server checks
 *   it (signature, expiry, revocation, the `mcp:use` scope), and the call
 *   runs as the user MCP key of its client and user ({@see McpOAuthTokens},
 *   made on the first call) on the panel's own MCP server ({@see McpRouter},
 *   handed the key as {@see McpRouter::OAUTH_TOKEN}); an invalid one is a
 *   401 `invalid_token` before anything else;
 * - when that key is revoked, expired or deleted on the tokens page, the
 *   connection ends: the client gets `invalid_token` and has to ask the user
 *   again, and the next approval makes a new key;
 * - every 401 names the protected resource metadata (RFC 9728 §5.1,
 *   laravel/mcp's `Mcp::oauthRoutes()`), so an MCP client without a token
 *   discovers the authorization server;
 * - discovery (`/.well-known/oauth-*`) and `/mcp` name the panel's own host;
 * - while MCP is turned off, `/mcp` is refused before any bearer is read or
 *   any key made ({@see McpTurnedOff}); so is an OAuth bearer the admin's
 *   switch or IP allowlists refuse ({@see UserApiFirewall}, before the first
 *   call makes its key), or of a user the edition's {@see UserApiPolicy}
 *   keeps off MCP.
 */
final class McpOAuthBearer
{
    /**
     * The container, not the servers: this runs for every request, and only an
     * `/mcp` call with an OAuth bearer may build Passport's resource server.
     */
    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('.well-known/oauth-*')) {
            $this->usePanelUrl();

            return $next($request);
        }
        if (! $request->is('mcp', 'mcp/check')) {
            return $next($request);
        }
        if (! $this->container->make(McpAvailability::class)->enabled()) {
            return McpTurnedOff::response(request: $request);
        }
        $this->usePanelUrl();

        $grant = null;
        $bearer = $request->bearerToken();
        // A key (`<id>|<secret>`: a user's, or a Connect AI token) is no OAuth bearer.
        if ($bearer !== null && McpGate::tokenId($bearer) === null) {
            [$clientId, $userId] = [null, null];
            try {
                $psr = $this->container->make(ResourceServer::class)->validateAuthenticatedRequest((new PsrHttpFactory)->createRequest($request));
                $clientId = Payload::nullableString($psr->getAttribute('oauth_client_id'));
                $userId = Payload::int($psr->getAttribute('oauth_user_id'));
                $scopes = Payload::strings($psr->getAttribute('oauth_scopes'));
                $connections = $this->container->make(McpOAuthTokens::class);
                $user = $userId === null ? null : $connections->userOf($userId);
                $refusal = $user === null || $clientId === null || $userId === null
                    ? null
                    : $this->container->make(UserApiFirewall::class)->oauthConnection($request, $clientId, $userId, static fn (): string => self::clientName($clientId));
                if ($refusal !== null) {
                    return McpTurnedOff::response($refusal, $request);
                }
                $policy = $this->container->make(UserApiPolicy::class);
                if ($user !== null && ! $policy->enabled($user, UserApiKind::MCP)) {
                    return McpTurnedOff::response(McpTurnedOff::forUser($policy->refusal($user, UserApiKind::MCP)), $request);
                }
                $token = $clientId !== null && $userId !== null && in_array(Registrar::OAUTH_SCOPE, $scopes, true)
                    ? $connections->for($clientId, $userId)
                    : null;
            } catch (OAuthServerException) {
                $token = null;
            }

            if ($token === null) {
                return response()->json(['message' => 'Unauthenticated.'], 401, ['WWW-Authenticate' => $this->challenge('invalid_token')]);
            }

            $request->attributes->set(McpRouter::OAUTH_TOKEN, $token);
            if ($clientId !== null && $userId !== null) {
                $grant = [$clientId, $userId];
            }
        }

        $response = $next($request);
        if ($response->getStatusCode() === 401) {
            if ($grant !== null) {
                $this->container->make(McpOAuthTokens::class)->release($grant[0], $grant[1]);
            }
            $response->headers->set('WWW-Authenticate', $this->challenge($grant === null ? null : 'invalid_token'));
        }

        return $response;
    }

    /**
     * Discovery and the `/mcp` challenge name the panel's own host (Settings,
     * else `APP_URL`), not the one the request arrived on (the server's IP, an
     * alias): laravel/mcp builds them with `url()`. The MCP client then sees
     * one issuer and one resource. The scheme is the request's: the container
     * nginx passes the visitor's https and the app trusts it, so an https
     * panel answers https here like everywhere else.
     */
    private function usePanelUrl(): void
    {
        $base = $this->container->make(PanelUrl::class)->base();
        if ($base === '') {
            return;
        }

        $this->container->make(UrlGenerator::class)->useOrigin($base);
    }

    private static function clientName(string $clientId): string
    {
        return Payload::nullableString(Passport::client()->newQuery()->whereKey($clientId)->value('name')) ?? 'MCP client';
    }

    /** laravel/mcp's own challenge (`AddWwwAuthenticateHeader`), with the RFC 6750 error when there is one. */
    private function challenge(?string $error = null): string
    {
        $challenge = 'Bearer realm="mcp", resource_metadata="'.route('mcp.oauth.protected-resource.nested', ['path' => 'mcp']).'"';

        return $error === null ? $challenge : $challenge.', error="'.$error.'"';
    }
}
