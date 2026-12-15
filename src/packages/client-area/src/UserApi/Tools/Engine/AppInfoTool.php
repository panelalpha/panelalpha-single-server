<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `app_info`: get app info and capabilities, the Engine's
 * `GET /projects/{username}/app/info`.
 */
final class AppInfoTool extends EngineTool
{
    public const string NAME = 'app_info';

    public const string TOOLSET = 'appusers';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/app/info';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get app info and capabilities',
            'description' => 'Get app info and capabilities',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
