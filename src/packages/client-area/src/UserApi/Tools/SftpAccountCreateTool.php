<?php

namespace PanelAlpha\ClientArea\UserApi\Tools;

/**
 * `sftp_account_create`: an SFTP account on a project, as the Client Area's
 * SFTP page adds one.
 */
final class SftpAccountCreateTool extends RouteTool
{
    public const string NAME = 'sftp_account_create';

    public const string ROUTE = 'client-area.hosting.sftp.store';

    public const string TOOLSET = 'sftpaccounts';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Add an SFTP account',
            'description' => 'Add an SFTP account to a project, signing in with a password or an SSH public key. The server puts the project\'s prefix before the username.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => self::projectName(),
                    'username' => ['type' => 'string', 'pattern' => '^[a-zA-Z0-9_]+$', 'maxLength' => 32, 'description' => 'The account name: letters, digits and `_`.'],
                    'type' => ['type' => 'string', 'enum' => ['password', 'public_key'], 'description' => 'How the account signs in: `password` or `public_key`.'],
                    'password' => ['type' => 'string', 'description' => 'With `type` `password`: the password.'],
                    'public_key' => ['type' => 'string', 'maxLength' => 4096, 'description' => 'With `type` `public_key`: an OpenSSH public key, for example `ssh-ed25519 AAAA...`.'],
                ],
                'required' => ['name', 'username', 'type'],
            ],
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
