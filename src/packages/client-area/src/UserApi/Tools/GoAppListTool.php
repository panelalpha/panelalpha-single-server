<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `go_app_list`: apps of the catalogue, a page at a time.
 */
final class GoAppListTool extends RouteTool
{
    public const string NAME = 'go_app_list';

    public const string ROUTE = 'go.apps';

    public const string TOOLSET = 'go';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List catalogue apps',
            'description' => 'List the apps of the catalogue that can be deployed as a project, a page at a time.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'q' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Words to look for.'],
                    'category' => ['type' => 'string', 'maxLength' => 100, 'description' => 'A category, as go_category_list answers it.'],
                    'sort' => ['type' => 'string', 'description' => 'The order.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The page, from 1.'],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Apps per page, at most 100.'],
                ],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
