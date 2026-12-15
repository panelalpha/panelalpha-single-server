<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ftp_account_delete`: one of a project's FTP accounts, deleted as the
 * Client Area's FTP page deletes it.
 */
final class FtpAccountDeleteTool extends RouteTool
{
    public const string NAME = 'ftp_account_delete';

    public const string ROUTE = 'client-area.hosting.ftp.destroy';

    public const string TOOLSET = 'ftpaccounts';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete an FTP account',
            'description' => 'Delete one of a project\'s FTP accounts. Its files stay.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The account\'s `user`, as ftp_account_list answers it.'],
                ],
                'required' => ['name', 'user'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
