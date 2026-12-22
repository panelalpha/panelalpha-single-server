<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Hosting\EnvFileConfirmation;

/**
 * A sign-in over a session that may hold another user's. What the previous
 * user proved or was given there must not pass to the new one; an admin's
 * sign-in in the same session is not the user's and stays.
 */
final class AccountSwitch
{
    /**
     * The session keys that belong to the signed-in user: the password
     * confirmations and the marks of a sign-in link (the paid edition's
     * "login as user" mark and the SSO mark).
     */
    private const array USER_KEYS = [
        'auth.password_confirmed_at',
        EnvFileConfirmation::SESSION_KEY,
        'adminloggedasuser',
        'user_sso_login',
    ];

    /** Call it before the guard signs `$next` in. */
    public static function to(Authenticatable $next, Request $request, StatefulGuard $guard): void
    {
        if (! $guard instanceof SessionGuard) {
            return;
        }

        $nextId = Payload::string($next->getAuthIdentifier());
        if (Payload::string($request->session()->get($guard->getName())) !== $nextId) {
            $request->session()->forget(self::USER_KEYS);
        }
        self::forgetOthersRememberCookie($nextId, $request, $guard);
    }

    /**
     * The browser would fall back to the previous user once the new session
     * ends. Their other remembered browsers keep the token.
     */
    private static function forgetOthersRememberCookie(string $nextId, Request $request, SessionGuard $guard): void
    {
        $cookie = Payload::string($request->cookies->get($guard->getRecallerName()));
        if ($cookie !== '' && explode('|', $cookie, 2)[0] !== $nextId) {
            $guard->getCookieJar()->queue($guard->getCookieJar()->forget($guard->getRecallerName()));
        }
    }
}
