<?php

namespace PanelAlpha\Community\Mcp\Tools;

use PanelAlpha\ClientArea\UserApi\Tools\RouteTool;

/**
 * `server_url_set`: the address the panel answers on, moved.
 */
final class ServerUrlSetTool extends RouteTool
{
    public const string NAME = 'server_url_set';

    public const string ROUTE = 'community.settings.url';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const string SCOPE = self::ACCOUNT;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Move the panel\'s address',
            'description' => 'Move the panel to another HTTPS address. Browsers and keys must use the new one afterwards.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The new address, for example `https://panel.example.com`.'],
                ],
                'required' => ['url'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
