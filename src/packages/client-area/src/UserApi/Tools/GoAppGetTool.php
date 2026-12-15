<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `go_app_get`: one app of the catalogue.
 */
final class GoAppGetTool extends RouteTool
{
    public const string NAME = 'go_app_get';

    public const string ROUTE = 'go.app';

    public const string TOOLSET = 'go';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a catalogue app',
            'description' => 'Read one app of the catalogue: what it is, its repository and how it deploys.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => ['type' => 'string', 'description' => 'The app\'s slug, as go_app_list answers it.'],
                ],
                'required' => ['slug'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
