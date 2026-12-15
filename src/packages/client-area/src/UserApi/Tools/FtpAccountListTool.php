<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ftp_account_list`: a project's FTP accounts, as the Client Area's FTP page
 * lists them.
 */
final class FtpAccountListTool extends RouteTool
{
    public const string NAME = 'ftp_account_list';

    public const string ROUTE = 'client-area.hosting.ftp.index';

    public const string TOOLSET = 'ftpaccounts';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s FTP accounts',
            'description' => 'List a project\'s FTP accounts, each with its directory and quota.',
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
