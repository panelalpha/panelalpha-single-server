<?php

namespace PanelAlpha\ClientArea\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;

/**
 * The answer of `<panel>/mcp` while MCP is turned off
 * ({@see \PanelAlpha\ClientArea\Contracts\McpAvailability}), or off for the
 * user an OAuth connection acts for
 * ({@see \PanelAlpha\ClientArea\Contracts\UserApiPolicy}), or for a key the
 * admin's switch or IP allowlists refuse
 * ({@see \PanelAlpha\ClientArea\UserApi\UserApiFirewall}): a JSON-RPC error
 * an MCP client can show, given before any Engine call.
 */
final class McpTurnedOff
{
    public const string MESSAGE = 'MCP is turned off in Settings.';

    public const string USER_MESSAGE = 'MCP is not available to your account.';

    /** The JSON-RPC error code of `/mcp`'s rate limit (implementation-defined server error range). */
    public const int TOO_MANY_REQUESTS_CODE = -32029;

    /** The rate-limit refusal with the limiter's numbers. */
    public const string TOO_MANY_REQUESTS = 'Rate limited: %d requests a minute. Retry after %d seconds.';

    /**
     * The message of a user MCP is off for: the panel's switch, or a service
     * that is suspended or not active, says so, as the Client Area's REST
     * answer does; any other reason of the policy (a plan that leaves MCP
     * out) stays the generic one.
     */
    public static function forUser(?string $refusal): string
    {
        return in_array($refusal, [self::MESSAGE, ServiceStatusGate::SUSPENDED, ServiceStatusGate::NOT_ACTIVE], true) ? $refusal : self::USER_MESSAGE;
    }

    public static function response(string $message = self::MESSAGE, ?Request $request = null): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => self::requestId($request),
            'error' => ['code' => -32001, 'message' => $message],
        ], 403);
    }

    /**
     * `throttle:mcp`'s 429 as a JSON-RPC error with the limiter's headers: the
     * framework's `{"message":"Too Many Attempts."}` is no JSON-RPC answer, so an
     * MCP client could not read it.
     *
     * @param  array<string, mixed>  $headers
     */
    public static function tooManyRequests(Request $request, array $headers): JsonResponse
    {
        // A client hands the model the body, not the headers: the limit and the
        // wait go into the error too, as the Engine's own MCP answers them.
        $limit = self::headerInt($headers, 'X-RateLimit-Limit');
        $retryAfter = self::headerInt($headers, 'Retry-After');
        $error = ['code' => self::TOO_MANY_REQUESTS_CODE, 'message' => 'Too Many Attempts.'];
        if ($limit !== null && $retryAfter !== null) {
            $error['message'] = sprintf(self::TOO_MANY_REQUESTS, $limit, $retryAfter);
            $error['data'] = ['retry_after' => $retryAfter, 'limit_per_minute' => $limit];
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => self::requestId($request),
            'error' => $error,
        ], 429, $headers);
    }

    /**
     * A limiter header as a whole number, or null when it is not there.
     *
     * @param  array<string, mixed>  $headers
     */
    private static function headerInt(array $headers, string $name): ?int
    {
        foreach ($headers as $key => $value) {
            if (is_string($key) && strcasecmp($key, $name) === 0 && is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * The id of the request answered: a JSON-RPC response carries the request's
     * id, null only when it cannot be read (no body, a batch, a body that is not
     * JSON), so a client matches the refusal to its call.
     */
    public static function requestId(?Request $request): string|int|null
    {
        if ($request === null || ! $request->isJson()) {
            return null;
        }
        $body = json_decode((string) $request->getContent(), true);
        if (! is_array($body) || array_is_list($body)) {
            return null;
        }
        $id = $body['id'] ?? null;

        return is_string($id) || is_int($id) ? $id : null;
    }
}
