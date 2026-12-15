<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `container_project_action`: all of a container project's containers started,
 * stopped, restarted or pulled.
 */
final class ContainerProjectActionTool extends RouteTool
{
    public const string NAME = 'container_project_action';

    public const string ROUTE = 'client-area.hosting.services.containers.action';

    public const string TOOLSET = 'containers';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const array FROM_PROJECT = ['service' => 'service', 'accountId' => 'id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Start, stop or restart a project',
            'description' => 'Start, stop or restart all of a container project\'s containers, or pull their images again.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'action' => ['type' => 'string', 'enum' => ['up', 'start', 'stop', 'restart', 'pull'], 'description' => '`up` or `start` starts them.'],
                ],
                'required' => ['name', 'action'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
