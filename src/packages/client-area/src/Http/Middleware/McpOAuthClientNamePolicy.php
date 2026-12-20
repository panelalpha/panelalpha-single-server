<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Http\Requests\UserApi\UserApiTokenStoreRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * On laravel/mcp's anonymous `POST /oauth/register`: the client's name the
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
    /** laravel/mcp takes the name as `client_name` (RFC 7591) or as `name`. */
    private const array NAME_FIELDS = ['client_name', 'name'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::NAME_FIELDS as $field) {
            if ($request->exists($field) && ! self::showable($request->input($field))) {
                return new JsonResponse([
                    'error' => 'invalid_client_metadata',
                    'error_description' => $field.' must show something and must not contain control, text-direction or invisible characters.',
                ], 400);
            }
        }

        return $next($request);
    }

    /**
     * A sent name the request trimmed to nothing (it was only invisible
     * characters) would show blank.
     */
    private static function showable(mixed $name): bool
    {
        return $name !== null && ! (is_string($name) && preg_match(UserApiTokenStoreRequest::UNSHOWABLE, $name) === 1);
    }
}
