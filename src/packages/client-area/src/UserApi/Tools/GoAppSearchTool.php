<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `go_app_search`: apps of the catalogue that match a search.
 */
final class GoAppSearchTool extends RouteTool
{
    public const string NAME = 'go_app_search';

    public const string ROUTE = 'go.search';

    public const string TOOLSET = 'go';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Search catalogue apps',
            'description' => 'Search the app catalogue for apps to deploy.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'q' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 200, 'description' => 'Words to look for, at least two characters.'],
                    'category' => ['type' => 'string', 'maxLength' => 100, 'description' => 'A category, as go_category_list answers it.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'How many, at most 50.'],
                ],
                'required' => ['q'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
