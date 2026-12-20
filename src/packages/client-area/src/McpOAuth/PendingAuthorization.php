<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use PanelAlpha\ClientArea\Support\Payload;
use Throwable;

/**
 * The MCP client's authorization request Passport's `GET /oauth/authorize`
 * keeps in the signed-in user's session until the consent page answers it.
 *
 * Passport issues the code to the user the request was made for, whoever
 * approves it, and a sign-in as someone else keeps the session's data. So a
 * request made for another user than the one signed in now is dropped.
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
     * The session, Passport's `auth_token` and the authorization request of
     * the signed-in user; null when there is none.
     *
     * @return array{Session, string, AuthorizationRequestInterface}|null
     */
    public static function of(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }
        $session = $request->session();
        $authToken = Payload::nullableString($session->get('authToken'));
        $authRequest = self::authRequestIn($session);

        if ($authToken === null || $authToken === '' || $authRequest === null) {
            return null;
        }
        if (! self::madeFor($authRequest, $request->user())) {
            $session->forget(['authToken', 'authRequest']);

            return null;
        }

        return [$session, $authToken, $authRequest];
    }

    private static function madeFor(AuthorizationRequestInterface $authRequest, mixed $user): bool
    {
        $owner = $authRequest->getUser()?->getIdentifier();

        return $user instanceof Authenticatable && $owner !== null && (string) $owner === Payload::string($user->getAuthIdentifier());
    }

    private static function authRequestIn(Session $session): ?AuthorizationRequestInterface
    {
        $serialized = Payload::nullableString($session->get('authRequest'));
        try {
            $authRequest = is_string($serialized) ? unserialize($serialized, ['allowed_classes' => self::ALLOWED_CLASSES]) : null;
        } catch (Throwable) {
            return null;
        }

        return $authRequest instanceof AuthorizationRequestInterface ? $authRequest : null;
    }
}
