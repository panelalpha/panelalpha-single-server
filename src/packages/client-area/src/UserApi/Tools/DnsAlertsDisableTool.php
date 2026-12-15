<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `dns_alerts_disable`: the alerts about a project's DNS turned off.
 */
final class DnsAlertsDisableTool extends RouteTool
{
    public const string NAME = 'dns_alerts_disable';

    public const string ROUTE = 'client-area.projects.dns.alerts.disable';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Turn DNS alerts off',
            'description' => 'Turn off the alerts about a project\'s domain not pointing here.',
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
