<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `service_options_get`: the options a new project on a service can choose.
 */
final class ServiceOptionsTool extends RouteTool
{
    public const string NAME = 'service_options_get';

    public const string ROUTE = 'client-area.hosting.services.instance_options';

    public const string TOOLSET = 'services';

    public const string SCOPE = self::ACCOUNT;

    public const array PARAMETERS = ['service' => 'service_id'];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read a service\'s project options',
            'description' => 'Read the options a new project on a service can choose.',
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
