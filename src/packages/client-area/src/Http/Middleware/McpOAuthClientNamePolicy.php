<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenStoreRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * On laravel/mcp's anonymous `POST /oauth/register`: the `client_name` the
 * consent page shows ("<client> asks for access to your projects") and the
 * client's key is named after. laravel/mcp takes any string, but control and
 * bidirectional override characters (U+202E, U+2066 to U+2069) could reorder
 * the consent sentence around the name. The name follows the rule of the
 * user's own key names
 * ({@see UserApiTokenStoreRequest::UNSHOWABLE}); anything that is not a
 * string is left to laravel/mcp's own validation. The refusal has RFC 7591
 * §3.2.2's shape, as laravel/mcp's own.
 */
final class McpOAuthClientNamePolicy
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->input('client_name');
        if (is_string($name) && preg_match(UserApiTokenStoreRequest::UNSHOWABLE, $name) === 1) {
            return new JsonResponse([
                'error' => 'invalid_client_metadata',
                'error_description' => 'client_name must not contain control or text-direction characters.',
            ], 400);
        }

        return $next($request);
    }
}
