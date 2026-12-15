<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_config_get`: the Engine's
 * `GET /projects/{username}/wp/config/{constant}`.
 */
final class WpConfigGetTool extends EngineTool
{
    public const string NAME = 'wp_config_get';

    public const string TOOLSET = 'wp';

    public const string METHOD = 'GET';

    public const string ACCESS = 'secret';

    public const string ENGINE_PATH = '/projects/{username}/wp/config/{constant}';

    public const array QUERY = [
        ...WordPressInstall::ARGUMENTS,
        'type' => 'type',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a WordPress wp-config constant',
            'description' => 'Reads one constant (or, with `type`, a variable) from wp-config.php via `wp config get`, read as JSON so the value keeps the type wp-config.php gives it: a string is a string, true and false are booleans, a number is a number, an array is a JSON array. An entry that is not defined is a 422 whose message says it is not defined. `DB_PASSWORD` and every entry whose name ends in `_KEY` or `_SALT` read as `"value": null, "masked": true`: they log in to the database and sign the site\'s login cookies. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'constant' => [
                    'description' => 'Constant name.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
                'type' => [
                    'description' => 'Look the name up as a constant, a variable, or either. Omitted: constant. One of: constant, variable, all.',
                    'type' => 'string',
                ],
            ], [
                'constant',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
