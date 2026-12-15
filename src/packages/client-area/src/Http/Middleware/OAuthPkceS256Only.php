<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On Passport's `GET /oauth/authorize`: the discovery document advertises
 * `S256` as the only PKCE method, but the authorization server also takes
 * `plain` (and treats a challenge without a method as `plain`). A `plain`
 * challenge is the verifier itself, so it protects nothing once the authorize
 * URL leaks. Any method but `S256` is refused here, for a guest too, with the
 * error body the authorization server gives.
 */
final class OAuthPkceS256Only
{
    public const string METHOD = 'S256';

    public const string HINT = 'Code challenge method must be `S256`.';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $challenge = $request->query('code_challenge');
        $method = $request->query('code_challenge_method');
        $hasChallenge = is_string($challenge) && $challenge !== '';

        if (($hasChallenge || $method !== null) && $method !== self::METHOD) {
            return self::refusal();
        }

        return $next($request);
    }

    private static function refusal(): JsonResponse
    {
        // The shape of the authorization server's own `invalid_request` (RFC 6749 §5.2 plus its `hint` and `message`).
        $description = 'The request is missing a required parameter, includes an invalid parameter value, includes a parameter more than once, or is otherwise malformed.';

        return new JsonResponse([
            'error' => 'invalid_request',
            'error_description' => $description,
            'hint' => self::HINT,
            'message' => $description,
        ], 400);
    }
}
