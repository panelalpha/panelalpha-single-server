<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `sftp_session_kill`: end the open SFTP sessions of one account, the Engine's
 * `POST /projects/{username}/sftp-accounts/{sftpUser}/kill-sessions`.
 */
final class SftpSessionKillTool extends EngineTool
{
    public const string NAME = 'sftp_session_kill';

    public const string TOOLSET = 'sftpaccounts';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/sftp-accounts/{sftpUser}/kill-sessions';

    public const array PATH = [
        'sftpUser' => 'sftpUser',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'End the open SFTP sessions of one account',
            'description' => 'Works for any project that has SFTP accounts, classic or container. Only the named account is affected: the project\'s other accounts share its Linux uid, so killing by uid would end their sessions too. A project or account that does not exist is a 404; an account with no open session answers 0, so the call is safe to repeat.',
            'inputSchema' => self::input([
                'sftpUser' => [
                    'description' => 'The SFTP account name, with or without its "<project username>_" prefix.',
                    'type' => 'string',
                ],
            ], [
                'sftpUser',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
