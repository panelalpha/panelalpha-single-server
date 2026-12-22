<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * A path in a project's home directory as the file manager writes it:
 * home-relative, no `.` or `..`, `''` for the home itself.
 */
final class HomePath
{
    /** Encoded, three times as long at most, it stays inside the Engine's 8 KB request line. */
    private const int MAX_BYTES = 2048;

    private const int MAX_DEPTH = 64;

    /** The Engine still reads a path below it as one below the home. */
    private const string OLD_HOME = '/var/www';

    /**
     * Normalize a home-relative path: reject an absolute one or a backslash,
     * resolve `.`/`..` (rejecting an escape) and allow `''` (the home root).
     *
     * @throws ValidationException
     */
    public static function normalize(string $path): string
    {
        // A path that is not UTF-8 cannot come from a listing, and the Engine
        // could never list what it would create (as with a file name).
        if (str_contains($path, "\0") || str_starts_with($path, '/') || str_contains($path, '\\') || ! mb_check_encoding($path, 'UTF-8')) {
            throw ValidationException::withMessages(['path' => ['Invalid path.']]);
        }

        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    throw ValidationException::withMessages(['path' => ['Invalid path.']]);
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return self::bounded($parts);
    }

    /**
     * A path as the Engine's own file routes take it, home-relative: they also read `/example.com`,
     * `/home/{username}/example.com` and `/var/www/example.com` as the home's `example.com`.
     *
     * @throws ValidationException
     */
    public static function fromEngine(Application $application, string $path): string
    {
        $home = self::home($application);
        if (self::isAtOrBelow($path, self::OLD_HOME)) {
            $path = $home.substr($path, strlen(self::OLD_HOME));
        }
        $clean = self::normalize(ltrim($path, '/'));

        return str_starts_with($path, '/') && self::isAtOrBelow('/'.$clean, $home)
            ? ltrim(substr('/'.$clean, strlen($home)), '/')
            : $clean;
    }

    private static function isAtOrBelow(string $path, string $folder): bool
    {
        return $path === $folder || str_starts_with($path, $folder.'/');
    }

    /** The project home the Engine records (`config.home_dir`), `/home/{username}` otherwise. */
    public static function home(Application $application): string
    {
        $payload = Payload::object($application->engine_payload ?? null);
        $config = Payload::object($payload['config'] ?? null);
        $details = Payload::object($payload['details'] ?? null);
        $home = Payload::nullableString($config['home_dir'] ?? ($details['home_dir'] ?? null));

        return $home !== null && $home !== '' ? rtrim($home, '/') : '/home/'.$application->engine_username;
    }

    /**
     * The Engine reads a path from its query string and checks it folder by
     * folder, so a path past these bounds would end in its 414 or outlast the
     * request; it is refused before any Engine call.
     *
     * @param  list<string>  $parts
     *
     * @throws ValidationException
     */
    private static function bounded(array $parts): string
    {
        $path = implode('/', $parts);
        $refusal = match (true) {
            strlen($path) > self::MAX_BYTES => sprintf('The path is longer than %d bytes.', self::MAX_BYTES),
            count($parts) > self::MAX_DEPTH => sprintf('The path is more than %d folders deep.', self::MAX_DEPTH),
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::withMessages(['path' => [$refusal]]);
        }

        return $path;
    }
}
