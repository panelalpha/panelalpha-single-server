<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On Passport's `GET /oauth/authorize` (after the `web` group started the
 * session): a guest signs in on the Client Area first. The consent page takes
 * the same authorize URL in `?resume=`, the Client Area login sends the user
 * back to the page, and the page resumes the request. `prompt=none` is left to
 * Passport, which answers the client `login_required`.
 *
 * `prompt` is a space-delimited string (OpenID Connect): an array
 * (`prompt[]=none`) is the authorization server's `invalid_request`.
 */
final class OAuthGuestToSignIn
{
    public const string CONSENT_PATH = '/connect-ai/authorize';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $value = $request->input('prompt');
        if ($value !== null && ! is_string($value)) {
            return self::invalidPrompt();
        }
        $prompt = explode(' ', (string) $value);
        if ($request->user() === null && ! in_array('none', $prompt, true)) {
            return redirect()->to(self::CONSENT_PATH.'?'.http_build_query(['resume' => $request->getRequestUri()]));
        }

        return $next($request);
    }

    private static function invalidPrompt(): JsonResponse
    {
        // The shape of the authorization server's own `invalid_request` (RFC 6749 §5.2 plus its `hint` and `message`).
        $description = 'The request is missing a required parameter, includes an invalid parameter value, includes a parameter more than once, or is otherwise malformed.';

        return new JsonResponse([
            'error' => 'invalid_request',
            'error_description' => $description,
            'hint' => 'Check the `prompt` parameter: a space-delimited string.',
            'message' => $description,
        ], 400);
    }
}
