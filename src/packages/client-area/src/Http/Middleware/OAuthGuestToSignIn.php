<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * On Passport's `GET /oauth/authorize` (after the `web` group started the
 * session): a guest signs in on the Client Area first. The consent page takes
 * the same authorize URL in `?resume=`, the Client Area login sends the user
 * back to the page, and the page resumes the request. `prompt=none` is left to
 * Passport, which answers the client `login_required`.
 *
 * `prompt=login` signs a signed-in user out and takes the same way through the
 * sign-in, as Passport would, but with the request kept in `?resume=`. The
 * session keeps Passport's `promptedForLogin` mark, so the resumed request
 * goes on instead of asking again.
 *
 * `prompt` is a space-delimited string (OpenID Connect): an array
 * (`prompt[]=none`) is the authorization server's `invalid_request`.
 */
final class OAuthGuestToSignIn
{
    public const string CONSENT_PATH = '/connect-ai/authorize';

    /** Passport's own session key for a sign-in its `prompt=login` asked for. */
    private const string PROMPTED_FOR_LOGIN = 'promptedForLogin';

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
        if (in_array('none', $prompt, true)) {
            return $next($request);
        }
        $asksToSignInAgain = in_array('login', $prompt, true);
        if ($request->user() === null) {
            return self::toSignIn($request, $asksToSignInAgain);
        }
        if ($asksToSignInAgain && ! $request->session()->get(self::PROMPTED_FOR_LOGIN, false)) {
            self::signOut($request);

            return self::toSignIn($request, true);
        }

        return $next($request);
    }

    private static function toSignIn(Request $request, bool $asksToSignInAgain): RedirectResponse
    {
        if ($asksToSignInAgain) {
            $request->session()->put(self::PROMPTED_FOR_LOGIN, true);
        }

        return redirect()->to(self::CONSENT_PATH.'?'.http_build_query(['resume' => $request->getRequestUri()]));
    }

    private static function signOut(Request $request): void
    {
        $guard = Auth::guard(Payload::string(config('passport.guard')) ?: null);
        if ($guard instanceof StatefulGuard) {
            $guard->logout();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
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
