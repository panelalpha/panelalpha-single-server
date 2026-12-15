<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_mcp_disable`: the WordPress MCP connector deactivated and removed from
 * a WordPress project, as the Client Area's WordPress MCP page disables it.
 */
final class WpMcpDisableTool extends RouteTool
{
    public const string NAME = 'wp_mcp_disable';

    public const string ROUTE = 'client-area.projects.wordpress.mcp.disable';

    public const string TOOLSET = 'wp-mcp';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Disable the WordPress MCP connector',
            'description' => 'Deactivate and delete the MCP connector plugin of a WordPress project; it runs in the background.',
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
