<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_language_set`: set the WordPress site language, the Engine's
 * `PUT /projects/{username}/wp/language`.
 */
final class WpLanguageSetTool extends EngineTool
{
    public const string NAME = 'wp_language_set';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/language';

    public const int ENGINE_TIMEOUT_SECONDS = 50;

    public const array BODY = [
        'language' => 'language',
        ...WordPressInstall::ARGUMENTS,
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Set the WordPress site language',
            'description' => 'Installs the language pack when needed and activates it via `wp language core install {language} --activate`. Optional `path` selects the install.',
            'inputSchema' => self::input([
                'language' => [
                    'description' => 'Locale code (e.g. pl_PL, de_DE, en_US). Example: pl_PL.',
                    'type' => 'string',
                ],
                ...WordPressInstall::properties(),
            ], [
                'language',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
