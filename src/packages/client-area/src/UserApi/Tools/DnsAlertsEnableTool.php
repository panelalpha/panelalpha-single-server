<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `dns_alerts_enable`: the alerts about a project's DNS turned on.
 */
final class DnsAlertsEnableTool extends RouteTool
{
    public const string NAME = 'dns_alerts_enable';

    public const string ROUTE = 'client-area.projects.dns.alerts.enable';

    public const string TOOLSET = 'domains';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Turn DNS alerts on',
            'description' => 'Turn on the alerts about a project\'s domain not pointing here.',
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
