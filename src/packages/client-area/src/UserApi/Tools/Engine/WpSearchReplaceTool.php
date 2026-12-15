<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `wp_search_replace`: search-replace a string in the WordPress install, the Engine's
 * `POST /projects/{username}/wp/search-replace`.
 */
final class WpSearchReplaceTool extends EngineTool
{
    public const string NAME = 'wp_search_replace';

    public const string TOOLSET = 'wpcli';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/wp/search-replace';

    public const int ENGINE_TIMEOUT_SECONDS = 50;

    public const array BODY = [
        'search' => 'search',
        'replacement' => 'replacement',
        'args' => 'args',
        ...WordPressInstall::ARGUMENTS,
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Search-replace a string in the WordPress install',
            'description' => 'Runs `wp search-replace {search} {replacement}`, optionally limited to some tables and with a few search-replace flags (`--dry-run`, `--skip-columns=…`, and so on). Optional `path` selects the install.',
            'inputSchema' => self::input([
                'search' => [
                    'description' => 'Must not start with \'-\': 422 with problems[].code search_option_like. Example: http://example.test.',
                    'type' => 'string',
                ],
                'replacement' => [
                    'description' => 'Used as sent; an empty string removes the search string. Must not start with \'-\': 422 with problems[].code replacement_option_like. Example: https://example.com.',
                    'type' => 'string',
                ],
                'args' => [
                    'description' => 'Table names (a * wildcard works) and these flags only: --dry-run, --precise, --all-tables, --all-tables-with-prefix, --regex, --skip-columns=<columns>, --regex-delimiter=<character>. Anything else is refused.',
                    'type' => 'array',
                ],
                ...WordPressInstall::properties(),
            ], [
                'search',
                'replacement',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
