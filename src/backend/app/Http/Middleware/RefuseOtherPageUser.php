<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use PanelAlpha\ClientArea\Support\Payload;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every tab of a browser shares one session, so a sign-in in another tab (a
 * second "login as user") changes the user under an open page. The Client Area
 * names the user its page was loaded for; a call for another one is refused,
 * so a form filled for one user is never saved to the other. A call without
 * the header (an API client, an older page) is not checked.
 *
 * On a route of another guard (the StyleManager saves as the admin who opened
 * the page with "login as user") the request's user is not the page's, so the
 * session's Client Area user is compared.
 */
final class RefuseOtherPageUser
{
    public const string HEADER = 'X-Page-User';

    public const string CODE = 'signed_in_user_changed';

    public const string MESSAGE = 'Another user signed in to this browser. Reload the page.';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $pageUser = $request->headers->get(self::HEADER);
        if ($pageUser === null || $pageUser === '' || ! $request->hasSession()) {
            return $next($request);
        }

        $user = self::clientAreaUser();
        if ($user !== null && Payload::string($user->getAuthIdentifier()) !== $pageUser) {
            return new JsonResponse(['message' => self::MESSAGE, 'code' => self::CODE], 409);
        }

        return $next($request);
    }

    private static function clientAreaUser(): ?Authenticatable
    {
        foreach (Arr::wrap(config('sanctum.guard', ['web'])) as $guard) {
            $user = Auth::guard(Payload::string($guard))->user();
            if ($user !== null) {
                return $user;
            }
        }

        return null;
    }
}
