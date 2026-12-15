<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_php_version_get`: the PHP version one of a project's domains runs.
 */
final class DomainPhpVersionGetTool extends RouteTool
{
    public const string NAME = 'domain_php_version_get';

    public const string ROUTE = 'client-area.hosting.domains.php_version.show';

    public const string TOOLSET = 'domainphp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a domain\'s PHP version',
            'description' => 'Read the PHP version one of a project\'s domains runs.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The domain, for example `shop.example.com`, as domain_list answers it.'],
                ],
                'required' => ['name', 'domain'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
