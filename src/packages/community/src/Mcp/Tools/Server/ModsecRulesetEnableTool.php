<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_ruleset_enable`: the Engine's
 * `PUT /modsec/rulesets/{name}/enable`, on the panel's own server.
 */
final class ModsecRulesetEnableTool extends AccountEngineTool
{
    public const string NAME = 'modsec_ruleset_enable';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/modsec/rulesets/{name}/enable';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Enable a ModSecurity ruleset',
            'description' => 'Enable a ModSecurity ruleset.',
            'inputSchema' => self::input([
                'name' => [
                    'type' => 'string',
                ],
            ], [
                'name',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
