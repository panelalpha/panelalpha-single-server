<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `sftp_server_info`: how to reach a project's SFTP server, and whether its
 * accounts get a shell.
 */
final class SftpServerInfoTool extends RouteTool
{
    public const string NAME = 'sftp_server_info';

    public const string ROUTE = 'client-area.hosting.sftp.server_info';

    public const string TOOLSET = 'sftpaccounts';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the SFTP server details',
            'description' => 'Read how to reach a project\'s SFTP server (host, port, host key) and whether its accounts get SSH or SFTP only.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                ],
                'required' => ['name'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
