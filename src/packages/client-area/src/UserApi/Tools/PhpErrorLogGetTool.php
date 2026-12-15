<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `php_error_log_get`: a project's PHP error log.
 */
final class PhpErrorLogGetTool extends RouteTool
{
    public const string NAME = 'php_error_log_get';

    public const string ROUTE = 'client-area.projects.php_logs.show';

    public const string TOOLSET = 'php-logs';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a project\'s PHP error log',
            'description' => 'Read a project\'s PHP error log: the end of it, or one page. '.WebserverLogGetTool::PAGED,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => WebserverLogGetTool::PAGE],
                    'size' => ['type' => 'integer', 'minimum' => 0, 'description' => WebserverLogGetTool::SIZE],
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
