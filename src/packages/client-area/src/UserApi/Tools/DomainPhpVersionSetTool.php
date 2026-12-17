<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `domain_php_version_set`: the PHP version of one of a project's domains,
 * set as the Client Area's PHP page sets it.
 */
final class DomainPhpVersionSetTool extends RouteTool
{
    public const string NAME = 'domain_php_version_set';

    public const string ROUTE = 'client-area.hosting.domains.php_version.update';

    public const string TOOLSET = 'domainphp';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change a domain\'s PHP version',
            'description' => 'Change the PHP version one of a project\'s domains runs; php_version_list answers the choices.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'domain' => ['type' => 'string', 'description' => 'The domain, for example `shop.example.com`, as domain_list answers it.'],
                    'php_version' => ['type' => 'string', 'maxLength' => 64, 'description' => 'The version, for example `8.3`, as php_version_list answers it.'],
                ],
                'required' => ['name', 'domain', 'php_version'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
