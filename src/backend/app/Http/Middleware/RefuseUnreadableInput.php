<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses input no route can read before any route acts on it. A JSON body
 * that does not decode would reach the route as no input at all, so a
 * create runs with its defaults. A form value with invalid UTF-8 passes the
 * `string` and `/u` rules and, once stored, breaks every JSON answer that
 * carries it.
 */
final class RefuseUnreadableInput
{
    public const string BROKEN_JSON = 'The request body is not valid JSON.';

    public const string NOT_UTF8 = 'The %s field must be valid UTF-8 text.';

    /**
     * @throws ValidationException keyed by the first field that is not UTF-8
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (self::hasBrokenJson($request)) {
            return response()->json(['message' => self::BROKEN_JSON], 400);
        }

        foreach ([$request->query->all(), $request->request->all()] as $input) {
            $field = self::firstNonUtf8Field($input);
            if ($field !== null) {
                throw ValidationException::withMessages([$field => [sprintf(self::NOT_UTF8, $field)]]);
            }
        }

        return $next($request);
    }

    private static function hasBrokenJson(Request $request): bool
    {
        // An MCP endpoint answers a broken body with JSON-RPC's own parse error.
        if (! $request->isJson() || $request->is('*/mcp')) {
            return false;
        }
        $content = $request->getContent();

        return trim($content) !== '' && ! json_validate($content);
    }

    /**
     * The dotted name of the first key or string value that is not UTF-8,
     * made printable so the refusal itself can be answered as JSON.
     *
     * @param  array<array-key, mixed>  $input
     */
    private static function firstNonUtf8Field(array $input, string $prefix = ''): ?string
    {
        foreach ($input as $key => $value) {
            $field = $prefix.$key;
            if (! mb_check_encoding((string) $key, 'UTF-8') || (is_string($value) && ! mb_check_encoding($value, 'UTF-8'))) {
                return (string) mb_scrub($field, 'UTF-8');
            }
            if (is_array($value)) {
                $nested = self::firstNonUtf8Field($value, $field.'.');
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }
}
