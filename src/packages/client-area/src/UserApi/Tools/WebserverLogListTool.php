<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `webserver_log_list`: a project's web server log files.
 */
final class WebserverLogListTool extends RouteTool
{
    public const string NAME = 'webserver_log_list';

    public const string ROUTE = 'client-area.projects.webserver_logs.index';

    public const string TOOLSET = 'domainlogfiles';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s web server logs',
            'description' => 'List a project\'s web server log files (access and error logs per domain).',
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
