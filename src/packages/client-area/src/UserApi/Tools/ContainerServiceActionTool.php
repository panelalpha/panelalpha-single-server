<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `container_service_action`: one container of a container project started,
 * stopped or restarted.
 */
final class ContainerServiceActionTool extends RouteTool
{
    public const string NAME = 'container_service_action';

    public const string ROUTE = 'client-area.hosting.services.containers.service_action';

    public const string TOOLSET = 'containers';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array FROM_PROJECT = ['service' => 'service', 'accountId' => 'id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Start, stop or restart a container',
            'description' => 'Start, stop or restart one container (Compose service) of a container project.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'container' => ['type' => 'string', 'description' => 'The Compose service, as container_list answers it.'],
                    'action' => ['type' => 'string', 'enum' => ['start', 'stop', 'restart']],
                ],
                'required' => ['name', 'container', 'action'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
