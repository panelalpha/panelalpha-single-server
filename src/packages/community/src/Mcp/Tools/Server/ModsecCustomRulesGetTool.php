<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_custom_rules_get`: the Engine's
 * `GET /modsec/custom-rules`, on the panel's own server.
 */
final class ModsecCustomRulesGetTool extends AccountEngineTool
{
    public const string NAME = 'modsec_custom_rules_get';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/modsec/custom-rules';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Get the custom ModSecurity rules',
            'description' => 'Get the custom ModSecurity rules.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
