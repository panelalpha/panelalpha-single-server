<?php

namespace App\Support;

use RuntimeException;

/**
 * Prepares the storage tree before the framework boots: a checkout run (tests,
 * `php artisan`) can see a fresh data directory the entrypoint never prepared,
 * and Blade needs `storage/framework/views` to exist.
 *
 * Workers can boot at the same time, so `is_dir`/`@mkdir`/`is_dir` tolerates a
 * concurrent creator; any other failure throws naming the path.
 */
final class StorageDirectories
{
    /**
     * @param  string  $root  the storage directory the paths are created under
     * @param  list<string>  $directories  paths relative to $root
     *
     * @throws RuntimeException when a directory cannot be created
     */
    public static function ensure(string $root, array $directories): void
    {
        foreach ($directories as $directory) {
            $path = $root.'/'.$directory;

            if (! is_dir($path) && ! @mkdir($path, 0777, true) && ! is_dir($path)) {
                throw new RuntimeException("Unable to create the storage directory [{$path}].");
            }
        }
    }
}
