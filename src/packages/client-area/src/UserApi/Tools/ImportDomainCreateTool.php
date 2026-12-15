<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `import_domain_create`: the project a WordPress import moves into.
 */
final class ImportDomainCreateTool extends RouteTool
{
    public const string NAME = 'import_domain_create';

    public const string ROUTE = 'client-area.projects.import.domain';

    public const string TOOLSET = 'projects';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Start an import',
            'description' => 'Make the project a WordPress site is imported into, on a service; answers the `domain_id` for import_start.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                    'url' => ['type' => 'string', 'description' => 'The old site\'s address.'],
                    'delegated_user_email' => ['type' => 'string', 'description' => 'Someone to share the project with.'],
                    'user_configurable_options' => ['type' => 'object', 'description' => 'The service\'s options for the project.'],
                ],
                'required' => ['service_id', 'url'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
