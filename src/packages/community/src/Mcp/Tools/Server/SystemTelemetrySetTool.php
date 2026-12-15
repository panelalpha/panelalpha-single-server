<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `system_telemetry_set`: the Engine's
 * `PUT /system/telemetry`, on the panel's own server.
 */
final class SystemTelemetrySetTool extends AccountEngineTool
{
    public const string NAME = 'system_telemetry_set';

    public const string TOOLSET = 'server';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/system/telemetry';

    public const array BODY = [
        'sending' => 'sending',
        'tier' => 'tier',
        'source_bundle' => 'source_bundle',
        'bug_reports' => 'bug_reports',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change what this engine reports about itself',
            'description' => 'Changes whether this engine sends failure reports (sending), how much they carry (tier: metadata, repo, log), when application source is uploaded with them (source_bundle: off, unexplained, failed) and whether bug reports may be filed. Uploading source sends the customer\'s code: ask the operator first. Refused 403 for a project-scoped token.',
            'inputSchema' => self::input([
                'sending' => [
                    'description' => 'Whether reports are sent at all.',
                    'type' => 'boolean',
                ],
                'tier' => [
                    'description' => 'How much a report carries: what failed, plus the repository, plus a redacted log tail. One of: metadata, repo, log. Example: log.',
                    'type' => 'string',
                ],
                'source_bundle' => [
                    'description' => 'When the application\'s source is uploaded with a report. One of: off, unexplained, failed. Example: off.',
                    'type' => 'string',
                ],
                'bug_reports' => [
                    'description' => 'Whether `pae telemetry:bug-report` may file reports.',
                    'type' => 'boolean',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: true),
        ];
    }
}
