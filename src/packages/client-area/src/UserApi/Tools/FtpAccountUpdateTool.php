<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ftp_account_update`: one of a project's FTP accounts, changed as the
 * Client Area's FTP page edits it.
 */
final class FtpAccountUpdateTool extends RouteTool
{
    public const string NAME = 'ftp_account_update';

    public const string ROUTE = 'client-area.hosting.ftp.update';

    public const string TOOLSET = 'ftpaccounts';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change an FTP account',
            'description' => 'Set a new password or quota on one of a project\'s FTP accounts. Only the fields passed change.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The account\'s `user`, as ftp_account_list answers it.'],
                    'password' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 255, 'description' => 'Its new password, at least 8 characters.'],
                    'unlimited_quota' => ['type' => 'boolean', 'description' => 'True for no disk quota.'],
                    'quota' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Its disk quota, in MB, when `unlimited_quota` is not true.'],
                ],
                'required' => ['name', 'user'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
