<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;

/**
 * Archive paths whose last upload the panel or the Engine refused.
 *
 * A refused upload writes nothing, so an earlier upload of the same name can
 * still sit at that path. Deploying the path would install that older archive
 * as if it were the one the client just sent; the deploy is refused until an
 * upload of that name is accepted again.
 */
final class RefusedArchives
{
    /** Longer than anyone leaves a refused upload before deploying it. */
    public const int TTL_SECONDS = 7 * 86400;

    public const string DEPLOY_REFUSED = 'The last upload of this archive was refused. Upload a valid archive, then deploy it.';

    public static function remember(Application $application, string $path): void
    {
        Cache::put(self::key($application, $path), true, self::TTL_SECONDS);
    }

    public static function forget(Application $application, string $path): void
    {
        Cache::forget(self::key($application, $path));
    }

    /**
     * @throws ValidationException
     */
    public static function assertDeployable(Application $application, string $path): void
    {
        if (Cache::has(self::key($application, $path))) {
            throw ValidationException::withMessages(['remote_filepath' => [self::DEPLOY_REFUSED]]);
        }
    }

    /** `/project//a/./b.zip` and `project/a/b.zip` name one file. */
    private static function key(Application $application, string $path): string
    {
        $segments = array_filter(
            explode('/', str_replace('\\', '/', $path)),
            static fn (string $segment): bool => $segment !== '' && $segment !== '.',
        );

        return 'refused-archive:'.$application->id.':'.sha1(implode('/', $segments));
    }
}
