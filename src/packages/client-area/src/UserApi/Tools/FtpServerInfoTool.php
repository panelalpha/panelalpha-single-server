<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ftp_server_info`: how to reach a project's FTP server.
 */
final class FtpServerInfoTool extends RouteTool
{
    public const string NAME = 'ftp_server_info';

    public const string ROUTE = 'client-area.hosting.ftp.server_info';

    public const string TOOLSET = 'ftpaccounts';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Read the FTP server details',
            'description' => 'Read how to reach a project\'s FTP server: its host and port.',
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
