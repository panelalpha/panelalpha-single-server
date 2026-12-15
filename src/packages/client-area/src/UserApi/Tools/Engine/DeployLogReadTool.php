<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `deploy_log_read`: the Engine's
 * `GET /projects/{username}/deploys/{deploy}/log`.
 */
final class DeployLogReadTool extends EngineTool
{
    public const string NAME = 'deploy_log_read';

    public const string TOOLSET = 'deploy-log';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/projects/{username}/deploys/{deploy}/log';

    public const array QUERY = [
        'offset' => 'offset',
        'max_bytes' => 'max_bytes',
    ];

    public const array DEFAULTS = [
        'max_bytes' => '49152',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a page of one kept deploy\'s log by its id',
            'description' => 'A page of one kept deploy\'s log from `offset`, by the id deploy_list names. While `more` is true, call again with `next_offset`. deploy_log_get follows the latest deploy instead. Container projects only.',
            'inputSchema' => self::input([
                'deploy' => [
                    'description' => 'Deploy id from the deploy list',
                    'type' => 'string',
                ],
                'offset' => [
                    'type' => 'integer',
                ],
                'max_bytes' => [
                    'description' => 'Page size in bytes, at least 1024. This tool sends 49152 when it is omitted.',
                    'minimum' => 1024,
                    'type' => 'integer',
                ],
            ], [
                'deploy',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
