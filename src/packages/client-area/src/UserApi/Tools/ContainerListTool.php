<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `container_list`: the containers of the user's container projects on one
 * service.
 */
final class ContainerListTool extends RouteTool
{
    public const string NAME = 'container_list';

    public const string ROUTE = 'client-area.hosting.services.containers.index';

    public const string TOOLSET = 'containers';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List containers',
            'description' => 'List the containers of your container projects on a service, with their state.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'service_id' => ['type' => 'integer', 'description' => 'The service, as service_list answers it.'],
                ],
                'required' => ['service_id'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
