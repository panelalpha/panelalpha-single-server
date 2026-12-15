<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `sftp_account_delete`: one of a project's SFTP accounts, deleted as the
 * Client Area's SFTP page deletes it.
 */
final class SftpAccountDeleteTool extends RouteTool
{
    public const string NAME = 'sftp_account_delete';

    public const string ROUTE = 'client-area.hosting.sftp.destroy';

    public const string TOOLSET = 'sftpaccounts';

    public const string METHOD = 'DELETE';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Delete an SFTP account',
            'description' => 'Delete one of a project\'s SFTP accounts. Its files stay.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The account\'s username, as sftp_account_list answers it.'],
                ],
                'required' => ['name', 'user'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
