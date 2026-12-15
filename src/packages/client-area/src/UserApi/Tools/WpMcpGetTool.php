<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `wp_mcp_get`: a WordPress project's MCP connector, its endpoint and the
 * client config an AI assistant connects with.
 */
final class WpMcpGetTool extends RouteTool
{
    public const string NAME = 'wp_mcp_get';

    public const string ROUTE = 'client-area.projects.wordpress.mcp.show';

    public const string TOOLSET = 'wp';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the WordPress MCP connector',
            'description' => 'Read a WordPress project\'s MCP connector: its state, its endpoint, whether the endpoint answers, and the client config an AI assistant connects with.',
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
