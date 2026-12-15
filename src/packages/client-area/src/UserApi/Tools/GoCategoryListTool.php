<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `go_category_list`: the categories of the app catalogue.
 */
final class GoCategoryListTool extends RouteTool
{
    public const string NAME = 'go_category_list';

    public const string ROUTE = 'go.categories';

    public const string TOOLSET = 'go';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List catalogue categories',
            'description' => 'List the categories of the app catalogue.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass,
            ],
            'annotations' => self::annotations(),
        ];
    }
}
