<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's `/oauth/*` routes run with the panel's session: its cookie is
 * Secure when the request is https; an explicit `SESSION_SECURE_COOKIE` still
 * wins.
 *
 * Nothing here forces https: the app trusts the container nginx's loopback
 * hop and reads the visitor's X-Forwarded-Proto, so `isSecure()`, `url()` and
 * Passport's links are https behind the Engine's TLS. The `web` group's
 * `SetSecureSessionCookie` does the same for the authorize pages.
 */
final class SecureSessionCookie
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('session.secure') === null) {
            config(['session.secure' => $request->isSecure()]);
        }

        return $next($request);
    }
}
