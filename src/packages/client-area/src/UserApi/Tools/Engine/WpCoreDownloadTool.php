<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_core_download`: download WordPress core files, the Engine's
 * `POST /projects/{username}/wp/core/download`.
 */
final class WpCoreDownloadTool extends EngineTool
{
    public const string NAME = 'wp_core_download';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/core/download';

    public const array BODY = [
        'locale' => 'locale',
        'version' => 'version',
        'path' => 'path',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Download WordPress core files',
            'description' => 'Runs `wp core download` into the install directory of a PHP hosting project, the first step of a new install: then create the database, `wp/config`, `wp/core/install` and `wp/language`. A directory that already holds WordPress core (wp-includes/version.php) is refused with 409 and never overwritten. A project running in its own containers is refused with 422: its WordPress comes from its image. Optional `path` selects the directory; omitted, the main domain document root is used.',
            'inputSchema' => self::input([
                'locale' => [
                    'description' => 'WordPress language to download. Omitted: en_US. Example: pl_PL.',
                    'type' => 'string',
                ],
                'version' => [
                    'description' => 'WordPress version, or `latest`. Omitted: the latest release. Example: 6.7.1.',
                    'type' => 'string',
                ],
                'path' => [
                    'description' => 'Directory to download into, inside the project home, read as the file manager reads a path: absolute, or relative to the home. On PHP hosting the top of the home belongs to root, so a new directory must go below an existing folder the project\'s account owns, such as the domain folder (`/example.com/blog`); `/blog` or `/tmp/wp` answer 422. The answer\'s `path` is where it went, and the directory checked for an existing core. Omitted: the main domain document root.',
                    'type' => 'string',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
