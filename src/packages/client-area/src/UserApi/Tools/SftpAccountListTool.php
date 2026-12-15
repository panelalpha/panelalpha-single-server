<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `sftp_account_list`: a project's SFTP accounts, as the Client Area's SFTP
 * page lists them.
 */
final class SftpAccountListTool extends RouteTool
{
    public const string NAME = 'sftp_account_list';

    public const string ROUTE = 'client-area.hosting.sftp.index';

    public const string TOOLSET = 'sftpaccounts';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'List a project\'s SFTP accounts',
            'description' => 'List a project\'s SFTP accounts and how each signs in.',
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
