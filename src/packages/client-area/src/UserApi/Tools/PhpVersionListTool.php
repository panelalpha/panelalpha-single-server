<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `php_version_list`: the PHP versions a project's domains can run.
 */
final class PhpVersionListTool extends RouteTool
{
    public const string NAME = 'php_version_list';

    public const string ROUTE = 'client-area.hosting.php.versions';

    public const string TOOLSET = 'domainphp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List PHP versions',
            'description' => 'List the PHP versions a project\'s domains can run (pass one to domain_php_version_set).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
