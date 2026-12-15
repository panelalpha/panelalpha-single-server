<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

/**
 * The arguments that pick the WordPress install a WP-CLI tool runs on, the
 * same in every such Engine operation: `path`, `service` and `skip_plugins`.
 */
final class WordPressInstall
{
    /** @var array<string, string> Engine parameter => argument */
    public const array ARGUMENTS = [
        'path' => 'path',
        'service' => 'service',
        'skip_plugins' => 'skip_plugins',
    ];

    /**
     * The arguments' input schema properties.
     *
     * @return array<string, array{description: string, type: string}>
     */
    public static function properties(): array
    {
        return [
            'path' => [
                'description' => 'WordPress directory. On PHP hosting it is inside the project home, read as the file manager reads a path: absolute, or relative to the home. Omitted: the main domain document root, or, on a project running in its own containers, the install the engine finds there. On such a project it is the directory as the container sees it, absolute or relative to its working directory.',
                'type' => 'string',
            ],
            'service' => [
                'description' => 'Compose service whose container runs WordPress, on a project running in its own containers. Omitted: the first container with both PHP and WordPress.',
                'type' => 'string',
            ],
            'skip_plugins' => [
                'description' => 'Run without loading plugins and themes (--skip-plugins --skip-themes), so a plugin or theme with a fatal error does not block the operation. Omitted: false.',
                'type' => 'boolean',
            ],
        ];
    }
}
