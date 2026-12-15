<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `env_file_meta`: the environment files of a container project.
 */
final class EnvFileMetaTool extends RouteTool
{
    public const string NAME = 'env_file_meta';

    public const string ROUTE = 'client-area.hosting.env_file.meta';

    public const string TOOLSET = 'env-vars';

    public const array FROM_PROJECT = ['instanceId' => 'id'];

    public const array DEFAULTS = ['resourceSegment' => 'projects'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s environment files',
            'description' => 'List the environment (.env) files of a container project, to read with env_file_get.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
