<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `container_service_logs`: the latest log lines of one container of a container
 * project.
 */
final class ContainerServiceLogsTool extends RouteTool
{
    public const string NAME = 'container_service_logs';

    public const string ROUTE = 'client-area.hosting.services.containers.logs';

    public const string TOOLSET = 'containers';

    public const array FROM_PROJECT = ['service' => 'service', 'accountId' => 'id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a container\'s logs',
            'description' => 'Read the latest log lines of one container (Compose service) of a container project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'container' => ['type' => 'string', 'description' => 'The Compose service, as container_list answers it.'],
                    'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'How many lines, at most 500.'],
                ],
                'required' => ['name', 'container'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
