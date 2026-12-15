<?php

namespace PanelAlpha\EngineClient\Support;

use JsonException;

/**
 * Masks the secrets of one Engine call before anything outside the client
 * sees it ({@see \PanelAlpha\EngineClient\Events\EngineCallFinished}).
 *
 * The rule, case-insensitive, with `-` read as `_`:
 *
 * - a header is masked when its name is `authorization`, `proxy_authorization`,
 *   `cookie` or `set_cookie`, or when it is a secret name below (so
 *   `X-Api-Key` and `X-Auth-Token` are masked);
 * - a JSON key (request and response, at any depth) or a query parameter is a
 *   secret name when it is exactly `key` or `pass`, or ends with `password`,
 *   `passwd`, `_pass`, `passphrase`, `secret`, `secrets`, `token`, `_key`,
 *   `apikey`, `credentials`, `authorization` or `cookie`: `db_password`,
 *   `git_token`, `client_secret`, `private_key`, `api_key`, `encryption_key`.
 *   `key_fingerprint`, `token_count` or `keys` stay, they only start with one;
 * - every value in an `env_vars` or `env` object is masked: a project's
 *   environment variables are its secrets whatever their names are;
 * - the user and password of a URL (`https://user:token@host`) in any text.
 *
 * A masked value becomes `[redacted]`, whatever it was (a string, a number, a
 * list). A body that is not text (invalid UTF-8) is not kept: it becomes
 * `[binary body, N bytes]`; a JSON body over {@see MAX_BODY_BYTES} is not
 * decoded and not kept either. Text that is not JSON is kept as it is, with
 * only the URL credentials masked.
 */
final class CallRedactor
{
    public const string MASK = '[redacted]';

    /** A body this large is not decoded to be masked, so it is not kept. */
    public const int MAX_BODY_BYTES = 1_048_576;

    private const array SECRET_HEADERS = ['authorization', 'proxy_authorization', 'cookie', 'set_cookie'];

    private const array EXACT = ['key', 'pass'];

    private const array SUFFIXES = [
        'password', 'passwd', '_pass', 'passphrase', 'secret', 'secrets', 'token', '_key', 'apikey',
        'credentials', 'authorization', 'cookie',
    ];

    /** Objects whose every value is a secret, whatever its key. */
    private const array SECRET_MAPS = ['env_vars', 'env'];

    public static function isSecretName(string $name): bool
    {
        $name = str_replace('-', '_', strtolower(trim($name)));
        if ($name === '') {
            return false;
        }
        if (in_array($name, self::EXACT, true)) {
            return true;
        }
        foreach (self::SUFFIXES as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $headers  name => value or list of values
     * @return array<string, list<string>>
     */
    public static function headers(array $headers): array
    {
        $masked = [];
        foreach (array_keys($headers) as $header) {
            $list = is_array($headers[$header]) ? array_values($headers[$header]) : [$headers[$header]];
            $name = (string) $header;
            $key = str_replace('-', '_', strtolower($name));
            $secret = in_array($key, self::SECRET_HEADERS, true) || self::isSecretName($name);
            $masked[$name] = array_map(
                static fn (mixed $value): string => $secret ? self::MASK : self::text(is_scalar($value) ? (string) $value : ''),
                $list,
            );
        }

        return $masked;
    }

    /**
     * A decoded JSON object or list with every secret masked (recursively);
     * in a secret map every value is masked.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function masked(array $value, bool $secretMap = false): array
    {
        $masked = [];
        foreach (array_keys($value) as $key) {
            if ($secretMap || (is_string($key) && self::isSecretName($key))) {
                $masked[$key] = self::MASK;
            } elseif (is_array($value[$key])) {
                $masked[$key] = self::masked($value[$key], is_string($key) && in_array(strtolower($key), self::SECRET_MAPS, true));
            } elseif (is_string($value[$key])) {
                $masked[$key] = self::text($value[$key]);
            } elseif (is_scalar($value[$key])) {
                $masked[$key] = $value[$key];
            } else {
                $masked[$key] = null;
            }
        }

        return $masked;
    }

    /**
     * A body as it may be kept: JSON with its secrets masked (re-encoded),
     * other text with URL credentials masked, a placeholder for binary data.
     */
    public static function body(string $body): string
    {
        if ($body === '') {
            return '';
        }
        $bytes = strlen($body);
        if (! mb_check_encoding($body, 'UTF-8')) {
            return "[binary body, {$bytes} bytes]";
        }
        if ($bytes > self::MAX_BODY_BYTES) {
            return "[body of {$bytes} bytes, too large to keep]";
        }

        $trimmed = ltrim($body);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            try {
                return self::json(json_decode($body, true, 512, JSON_THROW_ON_ERROR));
            } catch (JsonException) {
                // Not JSON after all: kept as text.
            }
        }

        return self::text($body);
    }

    /**
     * A JSON value (a request's `json` option, a decoded answer) masked and
     * encoded.
     */
    public static function json(mixed $data): string
    {
        $encoded = json_encode(is_array($data) ? self::masked($data) : (is_string($data) ? self::text($data) : $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * A query string from parameters, secret ones masked.
     *
     * @param  array<array-key, mixed>  $query
     */
    public static function query(array $query): string
    {
        return http_build_query(self::masked($query), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Text with the user and password of every URL in it masked.
     */
    public static function text(string $text): string
    {
        return preg_replace('~\b([a-z][a-z0-9+.\-]*://)[^/\s:@"\'<>]+:[^/\s@"\'<>]+@~i', '$1'.self::MASK.'@', $text) ?? $text;
    }
}
