<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `ftp_account_create`: an FTP account on a project, as the Client Area's FTP
 * page adds one.
 */
final class FtpAccountCreateTool extends RouteTool
{
    public const string NAME = 'ftp_account_create';

    public const string ROUTE = 'client-area.hosting.ftp.store';

    public const string TOOLSET = 'ftpaccounts';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add an FTP account',
            'description' => 'Add an FTP account to a project: `user`@`domain`, limited to `directory`.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'maxLength' => 32, 'description' => 'The account name, the part before `@`.'],
                    'domain' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The project domain the account is under.'],
                    'password' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 255, 'description' => 'Its password, at least 8 characters.'],
                    'directory' => ['type' => 'string', 'maxLength' => 4096, 'description' => 'The directory it is limited to, from the home directory.'],
                    'unlimited_quota' => ['type' => 'boolean', 'description' => 'True for no disk quota.'],
                    'quota' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Its disk quota, in MB, when `unlimited_quota` is not true.'],
                ],
                'required' => ['name', 'user', 'domain', 'password'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
