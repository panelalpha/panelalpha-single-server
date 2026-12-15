<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `modsec_audit_log_download`: the Engine's
 * `GET /modsec/audit-log/files/{filename}`, on the panel's own server.
 */
final class ModsecAuditLogDownloadTool extends AccountEngineTool
{
    public const string NAME = 'modsec_audit_log_download';

    public const string TOOLSET = 'server';

    public const string METHOD = 'GET';

    public const string ACCESS = 'read';

    public const string ENGINE_PATH = '/modsec/audit-log/files/{filename}';

    public const bool RETURNS_FILE = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Download a ModSecurity audit log file',
            'description' => 'Reads a ModSecurity audit log file as it is stored, a rotated `.gz` still compressed, one window of bytes at a time: page through it with offset and length.',
            'inputSchema' => self::input([
                'filename' => [
                    'type' => 'string',
                ],
                'offset' => [
                    'description' => 'Byte to start reading at. Default 0; pass the previous result\'s next_offset to continue.',
                    'minimum' => 0,
                    'type' => 'integer',
                ],
                'length' => [
                    'description' => 'Bytes to read, at most 49152 (the default). The result says whether there is `more`.',
                    'minimum' => 1,
                    'maximum' => 49152,
                    'type' => 'integer',
                ],
            ], [
                'filename',
            ]),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
