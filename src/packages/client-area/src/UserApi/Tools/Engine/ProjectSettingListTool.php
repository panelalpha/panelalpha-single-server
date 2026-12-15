<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `project_setting_list`: list a project's settings, the Engine's
 * `GET /projects/{username}/settings`.
 */
final class ProjectSettingListTool extends EngineTool
{
    public const string NAME = 'project_setting_list';

    public const string TOOLSET = 'project-settings';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/settings';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s settings',
            'description' => 'Secret values are redacted; `set` says whether a value is present.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
