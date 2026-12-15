<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_ruleset_disable`: the Engine's
 * `PUT /modsec/rulesets/{name}/disable`, on the panel's own server.
 */
final class ModsecRulesetDisableTool extends AccountEngineTool
{
    public const string NAME = 'modsec_ruleset_disable';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/modsec/rulesets/{name}/disable';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Disable a ModSecurity ruleset',
            'description' => 'Disable a ModSecurity ruleset.',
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
