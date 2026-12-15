<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_ruleset_configs_set`: the Engine's
 * `PUT /modsec/rulesets/{name}/config-files`, on the panel's own server.
 */
final class ModsecRulesetConfigsSetTool extends AccountEngineTool
{
    public const string NAME = 'modsec_ruleset_configs_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/modsec/rulesets/{name}/config-files';

    public const array BODY = [
        'enable' => 'enable',
        'disable' => 'disable',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Toggle ModSecurity ruleset config files',
            'description' => 'Toggle ModSecurity ruleset config files.',
            'inputSchema' => self::input([
                'name' => [
                    'type' => 'string',
                ],
                'enable' => [
                    'description' => 'File names as config_files lists them; the .disabled suffix is optional.',
                    'type' => 'array',
                ],
                'disable' => [
                    'description' => 'File names as config_files lists them; the .disabled suffix is optional.',
                    'type' => 'array',
                ],
            ], [
                'name',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
