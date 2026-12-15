<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_audit_log_tail`: the Engine's
 * `GET /modsec/audit-log/files/{filename}/tail`, on the panel's own server.
 */
final class ModsecAuditLogTailTool extends AccountEngineTool
{
    public const string NAME = 'modsec_audit_log_tail';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/modsec/audit-log/files/{filename}/tail';

    public const array QUERY = [
        'limit' => 'limit',
    ];

    public const array DEFAULTS = [
        'limit' => '10',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Tail a ModSecurity audit log file',
            'description' => 'The audit log entries in the last 50 KB of the file, newest first.',
            'inputSchema' => self::input([
                'filename' => [
                    'type' => 'string',
                ],
                'limit' => [
                    'description' => 'The most entries to return, newest first, up to 500. This tool sends 10 when it is omitted.',
                    'minimum' => 1,
                    'maximum' => 500,
                    'type' => 'integer',
                ],
            ], [
                'filename',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
