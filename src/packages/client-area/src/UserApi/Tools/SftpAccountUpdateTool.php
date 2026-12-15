<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `sftp_account_update`: how one of a project's SFTP accounts signs in,
 * changed as the Client Area's SFTP page edits it.
 */
final class SftpAccountUpdateTool extends RouteTool
{
    public const string NAME = 'sftp_account_update';

    public const string ROUTE = 'client-area.hosting.sftp.update';

    public const string TOOLSET = 'sftpaccounts';

    public const string METHOD = 'PUT';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Change an SFTP account',
            'description' => 'Set how one of a project\'s SFTP accounts signs in: a new password or SSH public key.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'user' => ['type' => 'string', 'description' => 'The account\'s username, as sftp_account_list answers it.'],
                    'type' => ['type' => 'string', 'enum' => ['password', 'public_key'], 'description' => 'How the account signs in: `password` or `public_key`.'],
                    'password' => ['type' => 'string', 'description' => 'With `type` `password`: the password.'],
                    'public_key' => ['type' => 'string', 'maxLength' => 4096, 'description' => 'With `type` `public_key`: an OpenSSH public key, for example `ssh-ed25519 AAAA...`.'],
                ],
                'required' => ['name', 'user', 'type'],
            ],
            'annotations' => self::annotations(),
        ];
    }
}
