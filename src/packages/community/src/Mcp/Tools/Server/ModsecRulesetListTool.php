<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_ruleset_list`: the Engine's
 * `GET /modsec/rulesets`, on the panel's own server.
 */
final class ModsecRulesetListTool extends AccountEngineTool
{
    public const string NAME = 'modsec_ruleset_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/modsec/rulesets';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List ModSecurity rulesets',
            'description' => 'List ModSecurity rulesets.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
