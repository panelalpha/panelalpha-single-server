<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `domain_log_list`: the Engine's
 * `GET /projects/{username}/domains/{domain}/log-files`.
 */
final class DomainLogListTool extends EngineTool
{
    public const string NAME = 'domain_log_list';

    public const string TOOLSET = 'domainlogfiles';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/domains/{domain}/log-files';

    public const array QUERY = [
        'all_webservers' => 'all_webservers',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List log files for a domain',
            'description' => 'List log files for a domain.',
            'inputSchema' => self::input([
                'domain' => [
                    'type' => 'string',
                ],
                'all_webservers' => [
                    'type' => 'boolean',
                ],
            ], [
                'domain',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
