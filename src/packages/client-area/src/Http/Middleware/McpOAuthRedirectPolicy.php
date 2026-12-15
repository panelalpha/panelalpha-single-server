<?php

namespace PanelAlpha\ClientArea\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On laravel/mcp's anonymous `POST /oauth/register`: the redirect URIs a
 * client may register. Its own check takes any http(s) URL while
 * `mcp.redirect_domains` is `*`, and the panel cannot list the hosts of every
 * AI client, so the rule is OAuth 2.1's (RFC 8252 §7.3, §8.3): https on any
 * host, plain http on a loopback host only. A fragment is never part of a
 * redirect URI (RFC 6749 §3.1.2), and a wildcard would be matched literally,
 * so it can only mislead whoever reads the consent page. Anything that is not
 * a string, or not a URL at all, is left to laravel/mcp's own validation.
 * The refusal has RFC 7591 §3.2.2's shape, as laravel/mcp's own.
 */
final class McpOAuthRedirectPolicy
{
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $uris = $request->array('redirect_uris');
        foreach (array_keys($uris) as $index) {
            $problem = is_string($uris[$index]) ? self::problem($uris[$index]) : null;
            if ($problem !== null) {
                return new JsonResponse([
                    'error' => 'invalid_redirect_uri',
                    'error_description' => "redirect_uris.{$index} {$problem}",
                ], 400);
            }
        }

        return $next($request);
    }

    private static function problem(string $uri): ?string
    {
        if (str_contains($uri, '#')) {
            return 'must not contain a fragment.';
        }
        if (str_contains($uri, '*')) {
            return 'must not contain a wildcard.';
        }

        $scheme = parse_url($uri, PHP_URL_SCHEME);
        if (! is_string($scheme) || strtolower($scheme) !== 'http') {
            return null;
        }

        $host = parse_url($uri, PHP_URL_HOST);
        if (is_string($host) && in_array(strtolower($host), self::LOOPBACK_HOSTS, true)) {
            return null;
        }

        return 'must use https; plain http is allowed only for a loopback host (localhost, 127.0.0.1, [::1]).';
    }
}
