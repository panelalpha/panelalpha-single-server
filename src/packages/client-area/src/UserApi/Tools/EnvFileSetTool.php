<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `env_file_set`: one environment file of a container project, written. Over
 * MCP it is refused ({@see McpTool::CHANGES_ENV_VALUES}).
 */
final class EnvFileSetTool extends RouteTool
{
    public const string NAME = 'env_file_set';

    public const string ROUTE = 'client-area.hosting.env_file.update';

    public const string TOOLSET = 'env-vars';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool CHANGES_ENV_VALUES = true;

    public const array FROM_PROJECT = ['instanceId' => 'id'];

    public const array DEFAULTS = ['resourceSegment' => 'projects'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Write an environment file',
            'description' => 'Write one environment (.env) file of a container project, and restart the application to read it when asked. Refused over MCP: the Client Area asks for the account password before env values change.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'path' => ['type' => 'string', 'maxLength' => 1024, 'description' => 'The file, as env_file_meta answers it.'],
                    'mode' => ['type' => 'string', 'enum' => ['kv', 'raw'], 'description' => '`raw` or `kv`, as the Client Area\'s editor sends it; `contents` is written as it is either way.'],
                    'contents' => ['type' => 'string', 'maxLength' => 1048576, 'description' => 'The whole file.'],
                    'restart' => ['type' => 'boolean', 'description' => 'True to restart the application afterwards.'],
                ],
                'required' => ['name', 'path', 'mode', 'contents', 'restart'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
