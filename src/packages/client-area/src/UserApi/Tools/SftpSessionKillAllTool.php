<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `sftp_session_kill_all`: every open SFTP and SSH session of a project,
 * closed.
 */
final class SftpSessionKillAllTool extends RouteTool
{
    public const string NAME = 'sftp_session_kill_all';

    public const string ROUTE = 'client-area.hosting.sftp.disconnect_all';

    public const string TOOLSET = 'sftpaccounts';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Close every SFTP session',
            'description' => 'Close every open SFTP and SSH session of a project\'s accounts.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
