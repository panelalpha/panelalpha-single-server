<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * The MCP client's authorization request Passport's `GET /oauth/authorize`
 * keeps in the signed-in user's session until the consent page answers it.
 */
final class PendingAuthorization
{
    /** The classes Passport serialises an authorization request with (`RetrievesAuthRequestFromSession`). */
    private const array ALLOWED_CLASSES = [
        \League\OAuth2\Server\RequestTypes\AuthorizationRequest::class,
        \Laravel\Passport\Bridge\Client::class,
        \Laravel\Passport\Bridge\Scope::class,
        \Laravel\Passport\Bridge\User::class,
    ];

    /**
     * The session, Passport's `auth_token` and the authorization request;
     * null when there is none.
     *
     * @return array{Session, string, AuthorizationRequestInterface}|null
     */
    public static function of(Request $request): ?array
    {
        $session = $request->hasSession() ? $request->session() : null;
        $authToken = Payload::nullableString($session?->get('authToken'));
        $serialized = Payload::nullableString($session?->get('authRequest'));
        try {
            $authRequest = is_string($serialized) ? unserialize($serialized, ['allowed_classes' => self::ALLOWED_CLASSES]) : null;
        } catch (Throwable) {
            $authRequest = null;
        }

        if ($session === null || $authToken === null || $authToken === '' || ! $authRequest instanceof AuthorizationRequestInterface) {
            return null;
        }

        return [$session, $authToken, $authRequest];
    }
}
