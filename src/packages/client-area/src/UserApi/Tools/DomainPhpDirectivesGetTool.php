<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_php_directives_get`: the PHP settings (php.ini directives) of one
 * of a project's domains.
 */
final class DomainPhpDirectivesGetTool extends RouteTool
{
    public const string NAME = 'domain_php_directives_get';

    public const string ROUTE = 'client-area.hosting.domains.php_settings.show';

    public const string TOOLSET = 'domainphp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a domain\'s PHP settings',
            'description' => 'Read the PHP settings (php.ini directives such as `memory_limit`) of one of a project\'s domains.',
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
