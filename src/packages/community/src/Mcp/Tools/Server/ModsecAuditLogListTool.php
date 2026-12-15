<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_audit_log_list`: the Engine's
 * `GET /modsec/audit-log/files`, on the panel's own server.
 */
final class ModsecAuditLogListTool extends AccountEngineTool
{
    public const string NAME = 'modsec_audit_log_list';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/modsec/audit-log/files';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List ModSecurity audit log files',
            'description' => 'List ModSecurity audit log files.',
            'inputSchema' => self::input([], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
