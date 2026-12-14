<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Make the session and `XSRF-TOKEN` cookies Secure when the request is https
 * (behind the Engine's TLS proxy, via trusted `X-Forwarded-Proto`). Laravel
 * reads `session.secure` only from config, where `null` never becomes Secure.
 * An explicit `SESSION_SECURE_COOKIE` still wins. Runs before the session starts.
 */
final class SetSecureSessionCookie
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
