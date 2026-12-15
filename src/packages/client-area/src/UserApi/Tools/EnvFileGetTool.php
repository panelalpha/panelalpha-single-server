<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `env_file_get`: one environment file of a container project, its values
 * masked: they are shown in the Client Area only, after the account's
 * password ({@see \PanelAlpha\ClientArea\Hosting\EnvFileConfirmation}).
 */
final class EnvFileGetTool extends RouteTool
{
    public const string NAME = 'env_file_get';

    public const string ROUTE = 'client-area.hosting.env_file.show';

    public const string TOOLSET = 'env-vars';

    public const string ACCESS = 'secret';

    public const array FROM_PROJECT = ['instanceId' => 'id'];

    public const array DEFAULTS = ['resourceSegment' => 'projects'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read an environment file',
            'description' => 'Read one environment (.env) file of a container project: its names, with every value masked. The values are shown in the Client Area only.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => ['type' => 'string', 'maxLength' => 1024, 'description' => 'The file, as env_file_meta answers it.'],
                ],
                'required' => ['name', 'path'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
