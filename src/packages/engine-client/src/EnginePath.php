<?php

namespace PanelAlpha\EngineClient;

use PanelAlpha\EngineClient\Exceptions\InvalidEnginePathException;

/**
 * The one check every Engine request path passes before it is sent
 * ({@see EngineClient}): no value in it may lead out of the place it names.
 * Each segment, decoded at every level of percent-encoding, must be made of
 * names: none empty, `.` or `..`, and no `\` or control character anywhere.
 * An encoded `/` inside a name is kept (a WordPress plugin is
 * `akismet%2Fakismet.php`), as long as every part it separates is a name.
 *
 * The panel calls an Engine with its own token, which reaches every project
 * there, and a path is built from values a caller chose (a domain, a plugin, a
 * tool's argument). The Engine resolves dot segments and decodes `%2F` before
 * it routes, so `..` in such a value would turn
 * `/projects/alice/wp/options/{option}` into another operation, or into
 * another project. Without one, a value can only go deeper under its own path.
 */
final class EnginePath
{
    /** How many times a segment is decoded while looking for a way out. */
    private const int DECODE_LEVELS = 4;

    /**
     * The path, unchanged, when every segment is safe.
     *
     * @throws InvalidEnginePathException
     */
    public static function checked(string $path): string
    {
        $route = explode('?', $path, 2)[0];
        $trimmed = trim($route, '/');
        if ($trimmed === '') {
            return $path;
        }

        foreach (explode('/', $trimmed) as $segment) {
            if (! self::isSafeSegment($segment)) {
                throw InvalidEnginePathException::segment($segment);
            }
        }

        return $path;
    }

    /**
     * Whether one segment, as it goes on the wire, is made of names only.
     */
    public static function isSafeSegment(string $segment): bool
    {
        $value = $segment;
        for ($level = 0; $level <= self::DECODE_LEVELS; $level++) {
            if (str_contains($value, '\\') || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                return false;
            }
            foreach (explode('/', $value) as $part) {
                if ($part === '' || $part === '.' || $part === '..') {
                    return false;
                }
            }
            $decoded = rawurldecode($value);
            if ($decoded === $value) {
                return true;
            }
            $value = $decoded;
        }

        // Still decoding after every level: nothing honest is encoded that deep.
        return false;
    }

    /**
     * Whether a raw value is one name: what {@see isSafeSegment()} accepts,
     * and no `/` at all.
     */
    public static function isName(string $value): bool
    {
        return ! str_contains($value, '/') && self::isSafeSegment(rawurlencode($value));
    }
}
