<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `import_url_test`: whether a WordPress site can be imported from its
 * address.
 */
final class ImportUrlTestTool extends RouteTool
{
    public const string NAME = 'import_url_test';

    public const string ROUTE = 'client-area.projects.import.test_url';

    public const string TOOLSET = 'projects';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Check a site to import',
            'description' => 'Check the address of a WordPress site to import. The site itself is checked by import_connection_test, which logs into its WordPress admin.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string', 'description' => 'The site\'s address.'],
                    'ip_address' => ['type' => 'string', 'description' => 'The old server\'s IP address, when the domain already points here.'],
                ],
                'required' => ['url'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
