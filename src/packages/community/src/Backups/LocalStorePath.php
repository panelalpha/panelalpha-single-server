<?php

namespace PanelAlpha\Community\Backups;

/**
 * One spelling for a local backup directory, so `/x/`, `/x//y` and `/x/./y`
 * name the store at `/x` and `/x/y` and reuse its Engine container instead of
 * making a second one for the same directory.
 */
final class LocalStorePath
{
    public static function normalize(string $location): string
    {
        $segments = array_filter(
            explode('/', str_replace('\\', '/', trim($location))),
            static fn (string $segment): bool => $segment !== '' && $segment !== '.',
        );

        return '/'.implode('/', $segments);
    }
}
