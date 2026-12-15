<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_custom_rules_set`: the Engine's
 * `PUT /modsec/custom-rules`, on the panel's own server.
 */
final class ModsecCustomRulesSetTool extends AccountEngineTool
{
    public const string NAME = 'modsec_custom_rules_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/modsec/custom-rules';

    public const array BODY = [
        'rules' => 'rules',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Replace the custom ModSecurity rules',
            'description' => 'The rules go live only after the webserver config test parses them with every enabled ruleset, and, when they are loaded, passes the live config with them in place; otherwise the call answers 422 with what the test said and the live rules stay as they were. On nginx the test also runs them, and refuses rules that would switch ModSecurity off or to detection-only, stop the rules around them or the reading of request bodies, or deny an ordinary request; SecRuleEngine and ctl:ruleEngine are refused anywhere in the rules, skip is refused, and a skipAfter must name a SecMarker after it. An operator ModSecurity does not know is refused too, since ModSecurity would read it as a regular expression. Rule ids must be in 1100000-1199999. They apply once the `custom` ruleset is enabled and the mode is not off.',
            'inputSchema' => self::input([
                'rules' => [
                    'description' => 'The whole rule file: SecRule, SecAction, SecMarker and SecRuleRemove/Update directives. Empty clears it. Example: SecRule REQUEST_URI "@beginsWith /xyz" "id:1100001,phase:1,deny,status:403,log".',
                    'type' => 'string',
                ],
            ], [
                'rules',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
