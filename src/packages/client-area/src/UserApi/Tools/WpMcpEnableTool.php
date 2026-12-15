<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_mcp_enable`: the WordPress MCP connector installed and activated on a
 * WordPress project, as the Client Area's WordPress MCP page enables it.
 */
final class WpMcpEnableTool extends RouteTool
{
    public const string NAME = 'wp_mcp_enable';

    public const string ROUTE = 'client-area.projects.wordpress.mcp.enable';

    public const string TOOLSET = 'wp-mcp';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Enable the WordPress MCP connector',
            'description' => 'Install and activate the MCP connector on a WordPress project (WordPress 6.8 or newer); it runs in the background, and wp_mcp_get answers the state.',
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
